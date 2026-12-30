<?php
declare(strict_types=1);

namespace CertMock\Digicert;

use CertMock\Http\Response;
use CertMock\Log;
use CertMock\Util\Names;

/** 組織の登録と参照。 */
final class Organizations extends Handler
{
    /** 項目 => [必須か, 最大文字数] */
    private const FIELDS = [
        'name' => [true, 64], 'assumed_name' => [false, 64], 'address' => [true, 64], 'address2' => [false, 64],
        'city' => [true, 64], 'state' => [true, 64], 'zip' => [true, 40], 'country' => [true, 2],
        'telephone' => [true, 32],
    ];
    private const CONTACT_FIELDS = [
        'first_name' => 128, 'last_name' => 128, 'email' => 255, 'job_title' => 64, 'telephone' => 32,
        'telephone_extension' => 16,
    ];
    /** 応答に含める項目の順序 */
    private const ADDRESS = ['address', 'address2', 'zip', 'city', 'state', 'country', 'telephone'];
    /** 注文とは別に提出された認証が完了するまでの秒数（自動発行までの秒数が設定されていればそちらを使う） */
    private const VALIDATION_DELAYS = ['ov' => 30, 'ev' => 60];
    /** 知らない ID が注文に指定されたときの仮の住所 */
    private const PLACEHOLDER = [
        'address' => '1-1-1 Marunouchi', 'city' => 'Chiyoda-ku', 'state' => 'Tokyo', 'zip' => '100-0005',
        'country' => 'jp', 'telephone' => '03-0000-0000',
    ];

    public function create(): Response
    {
        $input = Input::fromRequest($this->request);
        $values = self::fields($input);
        $contacts = ['organization_contact' => self::contact($input->object('organization_contact'))];
        [$validations, $verified] = self::readValidations($input);
        $input->check();
        [$organization] = $this->register(
            $values,
            $contacts + $verified,
            $this->completions($validations, false),
            $input->bool('skip_duplicate_org_check')
        );
        return Response::json(['id' => $organization['id']], 201);
    }

    public function index(): Response
    {
        $rows = $this->app->db->all('SELECT * FROM organizations ORDER BY id');
        [$rows, $page] = $this->paginate($rows, 1000);
        $withValidation = ($this->request->query['include_validation'] ?? '') === 'true';
        $organizations = [];
        foreach ($rows as $row) {
            $details = self::details($row);
            unset($details['organization_contact']);
            $organizations[] = $details + ($withValidation ? ['validations' => self::validationList($row)] : []);
        }
        return Response::json(['organizations' => $organizations, 'page' => $page]);
    }

    public function show(string $id): Response
    {
        return Response::json(self::details($this->find(self::id($id))));
    }

    public function validation(string $id): Response
    {
        return Response::json(['validations' => self::validationList($this->find(self::id($id)))]);
    }

    /** 組織を認証に提出する。 */
    public function submit(string $id): Response
    {
        $organization = $this->find(self::id($id));
        $input = Input::fromRequest($this->request);
        [$validations, $verified] = self::readValidations($input);
        if ($validations === []) {
            $input->missing('validations');
        }
        $input->check();
        $this->save($organization, $verified, $this->completions($validations, false));
        return self::noContent();
    }

    /**
     * 注文に付ける組織を決める。
     *
     * @return array{0:array<string,mixed>, 1:bool} [組織, 新しく登録したか]
     */
    public function forOrder(Input $input, string $validation): array
    {
        $object = $input->object('organization');
        if (!$object->has('id') && !$object->has('name')) {
            $input->missing('organization');
        }
        $contacts = [];
        foreach ($object->objects('contacts') as $entry) {
            // ev_approver は verified_contact の旧名
            $types = ['organization_contact', 'technical_contact', 'verified_contact', 'ev_approver'];
            $type = $entry->choice('contact_type', $types, '', true);
            $contact = self::userOrContact($entry, 'user_id');
            if ($type === 'verified_contact' || $type === 'ev_approver') {
                $contacts['verified_contacts'][] = $contact;
            } else {
                $contacts[$type] = $contact;
            }
        }

        $existing = null;
        $values = [];
        $evSubmitted = false;
        if ($object->has('id')) {
            // 本番で使っている組織 ID をそのまま渡せるよう、知らない ID は（EV も提出済みの）仮の組織として扱う
            $id = $object->int('id') ?? 0;
            if ($id < 1) {
                $object->invalid('id', 'The value must be the ID of an organization.');
            }
            $existing = $this->row($id);
            $values = ['id' => $id, 'name' => "Mock Organization $id"] + self::PLACEHOLDER;
            $evSubmitted = $existing === null || array_key_exists('ev', self::decode($existing['validations']));
        } elseif ($object->has('name')) {
            $values = self::fields($object);
            if (!isset($contacts['organization_contact']) && $object->object('organization_contact')->has('email')) {
                $contacts['organization_contact'] = self::contact($object->object('organization_contact'));
            }
        }
        if ($validation === 'ev' && !$evSubmitted && !isset($contacts['verified_contacts'])) {
            $object->fail(
                'required_param:organization.contacts',
                'A verified_contact is required because the organization has not been submitted for EV validation.'
            );
        }
        $input->check();

        $submitted = $this->completions($validation === 'ev' ? ['ov', 'ev'] : ['ov'], true);
        if ($existing !== null) {
            return [$this->save($existing, $contacts, $submitted), false];
        }
        [$organization, $created] = $this->register(
            $values,
            $contacts,
            $submitted,
            $object->bool('skip_duplicate_org_check')
        );
        return [$organization, $created && !$object->has('id')];
    }

    /** 指定した種別の認証が済んでいるか。 @param array<string,mixed> $row */
    public static function isValidated(array $row, string $validation): bool
    {
        $completedAt = self::decode($row['validations'])[$validation] ?? null;
        return $completedAt !== null && $completedAt <= time();
    }

    /**
     * 連絡先を読む。
     *
     * @param array<int,string> $required email のほかに必須の項目
     * @return array<string,string>
     */
    public static function contact(Input $input, array $required = ['first_name', 'last_name']): array
    {
        $contact = [];
        foreach (self::CONTACT_FIELDS as $name => $max) {
            $value = $name === 'email'
                ? $input->email($name, true)
                : $input->string($name, in_array($name, $required, true), $max);
            if ($value !== '') {
                $contact[$name] = $value;
            }
        }
        return $contact;
    }

    /** 既存のユーザーの ID か、新しい連絡先。新しい連絡先では、役職と電話番号も必須になる。 @return array<string,mixed> */
    private static function userOrContact(Input $input, string $idName): array
    {
        return $input->has($idName)
            ? ['id' => $input->int($idName)] + self::USER_DETAILS
            : self::contact($input, ['first_name', 'last_name', 'job_title', 'telephone']);
    }

    /** 注文情報に含める organization。 @return array<string,mixed> */
    public function summary(int $id): array
    {
        $row = $this->find($id);
        return ['id' => $row['id'], 'name' => $row['name']]
            + ($row['assumed_name'] !== '' ? ['assumed_name' => $row['assumed_name']] : [])
            + ['display_name' => self::displayName($row), 'is_active' => true]
            + array_intersect_key($row, ['city' => 1, 'state' => 1, 'country' => 1, 'telephone' => 1]);
    }

    /** 組織に登録されている連絡先。 @return array<string,mixed> contact_type => 連絡先 */
    public function contacts(int $id): array
    {
        return self::decode($this->find($id)['contacts']);
    }

    /** @return array<int,array<string,mixed>> */
    public function validations(int $id): array
    {
        return self::validationList($this->find($id));
    }

    /** 認証に提出した種別と、その状態。 @return array<int,array<string,mixed>> */
    private static function validationList(array $row): array
    {
        $list = [];
        $contacts = self::decode($row['contacts']);
        foreach (self::decode($row['validations']) as $type => $completedAt) {
            [$name, $description] = Products::VALIDATIONS[$type];
            $validation = ['type' => $type, 'name' => $name, 'description' => $description];
            $isActive = self::isValidated($row, $type);
            if ($isActive) {
                $validation['date_created'] = self::iso($completedAt);
                $validation['validated_until'] = self::iso($completedAt + 397 * self::DAY);
            }
            $validation['status'] = $isActive ? 'active' : 'pending';
            if ($type === 'ev') {
                $validation['verified_users'] = array_map(static fn (array $user): array => array_intersect_key(
                    $user + ['id' => 0],
                    ['id' => 1, 'first_name' => 1, 'last_name' => 1]
                ), $contacts['verified_contacts'] ?? []);
            }
            $list[] = $validation;
        }
        return $list;
    }

    /** @return array<string,string> */
    private static function fields(Input $input): array
    {
        $values = [];
        foreach (self::FIELDS as $name => [$required, $max]) {
            $values[$name] = $input->string($name, $required, $max);
        }
        // 別名があれば「名称 (別名)」の形で証明書に載るため、記号の分を引いた長さに制限される
        if ($values['assumed_name'] !== '' && Input::length($values['name'] . $values['assumed_name']) > 61) {
            $input->fail('rfc5280_org_name_too_long', 'The combined length of name and assumed_name must not exceed 61.');
        }
        if ($values['country'] !== '' && !Names::isCountry($values['country'])) {
            $input->invalid('country', 'The value must be an ISO 3166-1 alpha-2 country code.');
        }
        $values['country'] = strtolower($values['country']);
        return $values;
    }

    /**
     * validations 配列を読む。OV / EV 以外の種別はモックでは扱わないので無視する。
     *
     * @return array{0:array<int,string>, 1:array<string,mixed>} [種別, 連絡先]
     */
    private static function readValidations(Input $input): array
    {
        $types = [];
        $verified = [];
        foreach ($input->objects('validations') as $entry) {
            $type = $entry->string('type', true);
            if (isset(Products::VALIDATIONS[$type])) {
                $types[] = $type;
            }
            foreach ($type === 'ev' ? $entry->objects('verified_users') : [] as $user) {
                $verified[] = self::userOrContact($user, 'id');
            }
            if ($type === 'ev' && $verified === []) {
                $entry->missing('verified_users');
            }
        }
        return [$types, $verified === [] ? [] : ['verified_contacts' => $verified]];
    }

    /**
     * 組織を登録する。同じ内容の組織がすでにあれば、もっとも古いものを使う。
     *
     * @param array<string,mixed> $values
     * @param array<string,mixed> $contacts
     * @param array<string,int|null> $validations 認証に提出する種別 => 完了する時刻
     * @return array{0:array<string,mixed>, 1:bool} [組織, 新しく登録したか]
     */
    private function register(array $values, array $contacts, array $validations, bool $force): array
    {
        $same = $this->app->db->row(
            'SELECT * FROM organizations WHERE name = :name AND assumed_name = :assumed_name AND address = :address
             AND city = :city AND state = :state AND country = :country ORDER BY id LIMIT 1',
            array_intersect_key($values, array_flip(['name', 'address', 'city', 'state', 'country']))
                + ['assumed_name' => $values['assumed_name'] ?? '']
        );
        if ($same !== null && !$force) {
            return [$this->save($same, $contacts, $validations), false];
        }
        $id = $this->app->db->insert('organizations', $values + ['created_at' => time()]);
        $detail = ['organization_id' => $id];
        $this->orders->audit('organization.create', "組織を登録しました（{$values['name']}）", null, null, $detail);
        return [$this->save($this->find($id), $contacts, $validations), true];
    }

    /**
     * 認証が完了する時刻を決める。
     *
     * @param array<int,string> $types 認証に提出する種別
     * @param bool $withOrder 注文に伴う提出か。注文の組織認証と同時に完了するので、時刻は決めない（null）
     * @return array<string,int|null> 種別 => 時刻
     */
    private function completions(array $types, bool $withOrder): array
    {
        $completions = [];
        foreach ($types as $type) {
            if ($this->app->settings->enabled('digicert_prevalidated')) {
                $completions[$type] = time();
            } elseif ($withOrder) {
                $completions[$type] = null;
            } else {
                $completions[$type] = time() + ($this->app->settings->issueDelay($type) ?? self::VALIDATION_DELAYS[$type]);
            }
        }
        return $completions;
    }

    /**
     * 連絡先を差し替え、まだ提出されていない種別を認証に提出する。
     * 注文に伴って提出しただけの種別（null）は、あらためて組織だけで提出すれば、注文の結果を待たずに完了する。
     *
     * @param array<string,mixed> $row
     * @param array<string,mixed> $contacts
     * @param array<string,int|null> $validations 種別 => 完了する時刻
     * @return array<string,mixed>
     */
    private function save(array $row, array $contacts, array $validations): array
    {
        $submitted = self::decode($row['validations']);
        foreach ($validations as $type => $completedAt) {
            $submitted[$type] = $submitted[$type] ?? $completedAt;
        }
        $this->app->db->update('organizations', $row['id'], [
            'contacts' => Log::json($contacts + self::decode($row['contacts'])),
            'validations' => Log::json($submitted),
        ]);
        return $this->find($row['id']);
    }

    /** @return array<string,mixed> */
    private function find(int $id): array
    {
        $row = $this->row($id);
        if ($row === null) {
            throw ApiError::notFound('organization');
        }
        return $row;
    }

    /** @return array<string,mixed>|null */
    private function row(int $id): ?array
    {
        return $this->app->db->row('SELECT * FROM organizations WHERE id = ?', [$id]);
    }

    /** @return array<string,mixed> */
    private static function decode(string $json): array
    {
        return (array) json_decode($json, true);
    }

    /** @param array<string,mixed> $row */
    private static function displayName(array $row): string
    {
        return $row['name'] . ($row['assumed_name'] !== '' ? " ({$row['assumed_name']})" : '');
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private static function details(array $row): array
    {
        $details = ['id' => $row['id'], 'status' => 'active', 'name' => $row['name']];
        if ($row['assumed_name'] !== '') {
            $details['assumed_name'] = $row['assumed_name'];
        }
        $details += ['display_name' => self::displayName($row), 'is_active' => true];
        foreach (self::ADDRESS as $name) {
            if ($row[$name] !== '') {
                $details[$name] = $row[$name];
            }
        }
        $details['container'] = ['id' => self::CONTAINER['id'], 'parent_id' => 0] + self::CONTAINER;
        $contact = self::decode($row['contacts'])['organization_contact'] ?? self::USER_DETAILS;
        return $details + ['organization_contact' => $contact + ['id' => 0]];
    }
}
