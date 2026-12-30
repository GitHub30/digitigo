<?php
declare(strict_types=1);

namespace CertMock\Sectigo;

use CertMock\Http\Response;
use CertMock\Orders;
use CertMock\Util\Names;

/** ドメイン認証（DCV）に関する操作。 */
final class Validation extends Handler
{
    public const EMAIL_LIST_PARAMS = self::LOGIN + [
        'saspSessionID' => 16, 'domainName' => 255, 'responseFormat' => Params::INT,
    ];

    public const UPDATE_PARAMS = self::LOGIN + [
        'orderNumber' => 128, 'baseOrderNumber' => Params::INT, 'domainName' => 255, 'newMethod' => 32,
        'newDCVEmailAddress' => 255, 'dcvTemplateID' => Params::INT,
        // 仕様書では 255 文字と 32 文字だが、複数ドメインの指定にはそれより長い値が必要になる
        'domainNames' => 32767, 'newMethods' => 32767, 'newDCVEmailAddresses' => 32767,
    ];

    public const RESEND_PARAMS = self::LOGIN + [
        'orderNumber' => 128, 'baseOrderNumber' => Params::INT, 'dcvEmailAddress' => 255, 'dcvTemplateID' => Params::INT,
    ];

    public const DETAILS_PARAMS = self::LOGIN + [
        'SID' => 16, 'orderNumber' => 128, 'showStatusDetails' => Params::FLAG, 'responseFormat' => Params::INT,
    ];

    private const METHOD_NAMES = [
        'HTTP_CSR_HASH' => 'HTTP CSR Hash', 'HTTPS_CSR_HASH' => 'HTTPS CSR Hash', 'CNAME_CSR_HASH' => 'CNAME CSR Hash',
        'DNSTXT_RANDOM_VALUE' => 'DNS TXT Random Value',
    ];

    /** !GetDCVEmailAddressList */
    public function emailAddressList(): Response
    {
        $name = strtolower(Names::withoutWildcard($this->params->need('domainName')));
        if (Names::isPublicIp($name)) {
            throw new ApiError(-19);
        }
        if (Names::isIp($name) || preg_match('/^[a-z0-9-]+$/D', $name)) {
            throw new ApiError(-37);
        }
        if (!Names::isFqdn($name)) {
            throw new ApiError(-4, 'domainName');
        }
        $this->app->operation->result = '0';
        $emails = Names::dcvEmails($name);
        if ($this->format === Reply::JSON) {
            $levels = [];
            foreach ($emails as $level => $addresses) {
                $levels["level{$level}_email"] = $addresses;
            }
            return Reply::json(['domain_name' => Names::registeredDomain($name)] + $levels);
        }
        $lines = ['0', "domain_name\t" . Names::registeredDomain($name)];
        foreach ($emails as $level => $addresses) {
            foreach ($addresses as $address) {
                $lines[] = "level{$level}_email\t$address";
            }
        }
        return Reply::text($lines);
    }

    /** !AutoUpdateDCV */
    public function update(): Response
    {
        [$order, $certificate] = $this->locateOpen();
        $rows = [];
        $pending = [];
        foreach ($this->orders->dcv($certificate['id']) as $dcv) {
            $rows[$dcv['dns_name']] = $dcv;
            if ($dcv['status'] !== 'approved') {
                $pending[] = $dcv['dns_name'];
            }
        }
        foreach ($this->requestedChanges($order, $pending) as [$name, $method, $email]) {
            $name = strtolower($name);
            $isList = $this->params->has('domainNames');
            if (!isset($rows[$name])) {
                throw new ApiError(-4, $isList ? 'domainNames' : 'domainName');
            }
            if (!in_array($method, self::DCV_METHODS, true)) {
                throw new ApiError(-4, $isList ? 'newMethods' : 'newMethod');
            }
            if ($rows[$name]['status'] === 'approved') {
                throw new ApiError(-47);
            }
            if (Names::isWildcard($name) && strncmp($method, 'HTTP', 4) === 0) {
                throw new ApiError(-126);
            }
            if ($method === 'EMAIL' && !Names::isDcvEmail($email, $name)) {
                throw new ApiError($email === '' ? -3 : -4, $isList ? 'newDCVEmailAddresses' : 'newDCVEmailAddress');
            }
            $values = ['method' => $method];
            if ($method === 'EMAIL') {
                $values['email'] = strtolower($email);
            } elseif ($method === 'DNSTXT_RANDOM_VALUE') {
                $values += self::randomValue();
            }
            $this->orders->changeDcv($rows[$name]['id'], $values);
        }
        return $this->successful();
    }

    /** !ResendDCVEmail */
    public function resend(): Response
    {
        [$order, $certificate] = $this->locateOpen();
        $email = strtolower($this->params->get('dcvEmailAddress'));
        $sent = [];
        foreach ($this->orders->dcv($certificate['id']) as $dcv) {
            if ($dcv['status'] === 'approved') {
                continue;
            }
            if ($email !== '' && Names::isDcvEmail($email, $dcv['dns_name'])) {
                $this->orders->changeDcv($dcv['id'], ['method' => 'EMAIL', 'email' => $email]);
                $sent[] = $email;
            } elseif ($email === '' && $dcv['method'] === 'EMAIL') {
                if ($dcv['email'] === '') {
                    throw new ApiError(-3, 'dcvEmailAddress'); // 一度も宛先が指定されていない
                }
                $sent[] = $dcv['email'];
            }
        }
        if ($email !== '' && $sent === []) {
            throw new ApiError(-4, 'dcvEmailAddress');
        }
        $this->orders->audit(
            'domain.resend_email',
            $sent === []
                ? 'ドメイン認証の再確認を受け付けました'
                : 'ドメイン認証メールの再送を受け付けました（モックは送信しません）',
            $order['id'],
            $certificate['id'],
            $sent === [] ? [] : ['to' => array_values(array_unique($sent))]
        );
        return $this->successful();
    }

    /** !GetMDCDomainDetails */
    public function details(): Response
    {
        [$order, $certificate] = $this->locate('orderNumber');
        $domains = [];
        foreach ($this->orders->dcv($certificate['id']) as $dcv) {
            $isEmail = $dcv['method'] === 'EMAIL';
            $domains[] = [
                'domainName' => $dcv['dns_name'],
                'dcvMethod' => $isEmail ? $dcv['email'] : self::METHOD_NAMES[$dcv['method']],
                'dcvStatus' => $dcv['status'] === 'approved' ? 'Validated' : ($isEmail ? 'Email Sent' : 'Selected'),
            ];
        }
        $details = [];
        if ($this->params->flag('showStatusDetails')) {
            foreach ($this->statusDetails($order, $certificate) as $name => $value) {
                $details[$name === 'dcvStatus' ? 'dcvStatusCode' : $name] = $value;
            }
            unset($details['brandValStatus'], $details['maStatus']);
        }
        $this->app->operation->result = '0';
        if ($this->format === Reply::JSON) {
            return Reply::json(['domains' => $domains] + $details);
        }
        $fields = ['errorCode' => 0];
        foreach ($domains as $i => $domain) {
            foreach ($domain as $name => $value) {
                $fields[($i + 1) . '_' . $name] = $value;
            }
        }
        return Reply::form($fields + $details);
    }

    /** 未発行の証明書だけを対象とする。 @return array{0:array<string,mixed>, 1:array<string,mixed>} */
    private function locateOpen(): array
    {
        [$order, $certificate] = $this->locate('orderNumber', 'baseOrderNumber');
        if (!in_array($certificate['status'], Orders::OPEN, true)) {
            throw new ApiError(-4, 'orderNumber');
        }
        return [$order, $certificate];
    }

    /**
     * @param array<string,mixed> $order
     * @param array<int,string> $pending 認証が済んでいないドメイン。マルチドメイン以外では、これらすべてが対象になる
     * @return array<int,array{0:string, 1:string, 2:string}> [ドメイン, 新しい方法, メールアドレス]
     */
    private function requestedChanges(array $order, array $pending): array
    {
        if ($order['kind'] !== 'multi') {
            $method = $this->params->need('newMethod');
            if ($pending === []) {
                throw new ApiError(-47);
            }
            return array_map(
                fn (string $name): array => [$name, $method, $this->params->get('newDCVEmailAddress')],
                $pending
            );
        }
        if (!$this->params->has('domainNames')) {
            return [[
                $this->params->need('domainName'), $this->params->need('newMethod'), $this->params->get('newDCVEmailAddress'),
            ]];
        }
        $this->params->need('newMethods');
        $domains = $this->params->list('domainNames');
        $methods = $this->params->list('newMethods');
        // メールアドレスは、方法が EMAIL のドメインの分だけを順に並べる
        $emails = $this->params->list('newDCVEmailAddresses');
        if (count($methods) !== count($domains)) {
            throw new ApiError(-4, 'newMethods');
        }
        if (count($emails) > count(array_keys($methods, 'EMAIL', true))) {
            throw new ApiError(-4, 'newDCVEmailAddresses');
        }
        $changes = [];
        foreach ($domains as $i => $domain) {
            $changes[] = [$domain, $methods[$i], $methods[$i] === 'EMAIL' ? (string) array_shift($emails) : ''];
        }
        return $changes;
    }

    private function successful(): Response
    {
        $this->app->operation->result = '0';
        return Reply::form(['errorCode' => 0, 'errorMessage' => 'Successful']);
    }
}
