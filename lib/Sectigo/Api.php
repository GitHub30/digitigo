<?php
declare(strict_types=1);

namespace CertMock\Sectigo;

use CertMock\Http\Request;
use CertMock\Http\Response;
use CertMock\Services;
use CertMock\Util\Secrets;
use Throwable;

/** https://secure.trust-provider.com/products のモック。 */
final class Api
{
    /** saspSessionID や SID で接続した利用者の名前は、この後ろに ID の先頭を付けたものになる */
    public const SESSION = 'session ';

    private const TEXT_OR_FORM = ['0' => Reply::TEXT, '1' => Reply::FORM];
    private const FORM_ONLY = ['' => Reply::FORM];

    /** 操作ごとに異なるエラー文言（仕様書による） */
    private const UNNAMED_ARGUMENT = [-2 => 'Unrecognised argument!'];
    private const NEWER_WORDING = [
        -1 => 'Request was not made over HTTPS!', -2 => "'%s' is an unrecognized argument!",
    ];

    /** パス => [クラス, メソッド, 引数, responseFormat の値 => 形式（先頭が既定値）, エラー文言] */
    private const OPERATIONS = [
        '!AutoApplySSL' => [Enrollment::class, 'apply', Enrollment::APPLY_PARAMS, self::TEXT_OR_FORM, []],
        '!AutoReplaceSSL' => [
            Enrollment::class, 'replace', Enrollment::REPLACE_PARAMS, self::TEXT_OR_FORM,
            self::UNNAMED_ARGUMENT + [
                -18 => 'The Intranet Server Name may not be a Fully-Qualified Domain Name!',
                -19 => 'The Intranet Server Name may not be an Internet-accessible IP Address!',
            ],
        ],
        'download/CollectSSL' => [
            Certificates::class, 'collect', Certificates::COLLECT_PARAMS, self::TEXT_OR_FORM, self::UNNAMED_ARGUMENT,
        ],
        '!AutoRevokeSSL' => [
            Certificates::class, 'revoke', Certificates::REVOKE_PARAMS, self::TEXT_OR_FORM,
            self::UNNAMED_ARGUMENT + [
                -16 => 'Permission denied!',
                -20 => 'The certificate request has already been rejected!',
                -21 => 'The certificate has already been revoked!',
            ],
        ],
        '!GetDCVEmailAddressList' => [
            Validation::class, 'emailAddressList', Validation::EMAIL_LIST_PARAMS,
            ['1' => Reply::TEXT, '2' => Reply::JSON],
            self::UNNAMED_ARGUMENT + [-19 => 'The Domain Name may not be an Internet-accessible IP Address!'],
        ],
        '!AutoUpdateDCV' => [
            Validation::class, 'update', Validation::UPDATE_PARAMS, self::FORM_ONLY, self::NEWER_WORDING,
        ],
        '!ResendDCVEmail' => [
            Validation::class, 'resend', Validation::RESEND_PARAMS, self::FORM_ONLY, self::NEWER_WORDING,
        ],
        '!GetMDCDomainDetails' => [
            Validation::class, 'details', Validation::DETAILS_PARAMS, ['1' => Reply::FORM, '2' => Reply::JSON],
            self::NEWER_WORDING + [-16 => 'Permission denied!'],
        ],
    ];

    private Services $app;

    public function __construct(Services $app)
    {
        $this->app = $app;
    }

    public static function matches(string $path): bool
    {
        return strncmp($path, '/!', 2) === 0 || strncmp($path, '/download/', 10) === 0;
    }

    public function handle(Request $request): Response
    {
        $path = substr($request->path, 1);
        $this->app->operation->action = ltrim(basename($path), '!');
        if (!isset(self::OPERATIONS[$path])) {
            $this->app->operation->result = 'unknown';
            return Response::text("$path is not implemented by this mock server.\n", 404);
        }
        [$class, $method, $types, $formats, $messages] = self::OPERATIONS[$path];
        $format = (string) reset($formats);
        foreach ($request->post as $name => $value) {
            if (strcasecmp((string) $name, 'responseFormat') === 0 && is_string($value)) {
                $format = $formats[trim($value)] ?? $format; // エラーも指定された形式で返す
            }
        }
        try {
            return $this->app->db->transaction(function () use ($request, $class, $method, $types, $formats, $format): Response {
                $params = $this->authorize($request, $types, $formats);
                return (new $class($this->app, $params, $format, $this->app->operation->actorName))->$method();
            });
        } catch (ApiError $e) {
            $error = $e;
        } catch (Throwable $e) {
            error_log("certmock: $e");
            $error = new ApiError(-14);
        }
        $this->app->operation->result = (string) $error->getCode();
        return Reply::error($format, $error, $messages, $path === '!ResendDCVEmail');
    }

    /**
     * @param array<string,int|string> $types
     * @param array<int|string,string> $formats
     */
    private function authorize(Request $request, array $types, array $formats): Params
    {
        $settings = $this->app->settings;
        if ($settings->enabled('sectigo_require_https') && !$request->https) {
            throw new ApiError(-1);
        }
        if ($request->method !== 'POST') {
            throw new ApiError(-17);
        }
        $params = Params::read($request->post, $types);
        $login = $settings->get('sectigo_login');
        $session = $params->get('saspSessionID') . $params->get('SID');
        if ($session !== '') {
            // セッションを発行する API は再現していないので、認証情報を限定していないときだけ受け付ける
            if ($login !== '') {
                throw new ApiError(-16);
            }
            $this->app->operation->actorName = self::SESSION . substr($session, 0, 4);
        } else {
            $name = $params->need('loginName');
            $password = $params->need('loginPassword');
            if ($login !== '' && ($name !== $login || !Secrets::verify($password, $settings->get('sectigo_password_hash')))) {
                throw new ApiError(-16);
            }
            $this->app->operation->actorName = $name;
        }
        if ($params->has('responseFormat') && !isset($formats[$params->get('responseFormat')])) {
            throw new ApiError(-4, 'responseFormat');
        }
        return $params;
    }
}
