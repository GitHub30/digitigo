<?php
declare(strict_types=1);

namespace CertMock\Digicert;

use CertMock\Http\Request;
use CertMock\Http\Response;
use CertMock\Services;
use CertMock\Util\Secrets;
use Throwable;

/** https://www.digicert.com/services/v2 のモック。 */
final class Api
{
    /**
     * [メソッド, パス, クラス, 処理, ログに残す操作名]。上から順に調べる。
     * パスの * は 1 階層に一致し、処理の引数になる。
     */
    private const ROUTES = [
        ['GET', 'order/certificate', OrderInfo::class, 'index', 'order.list'],
        ['GET', 'order/certificate/status-changes', OrderInfo::class, 'statusChanges', 'order.status_changes'],
        ['POST', 'order/certificate/*', Ordering::class, 'create', 'order.create'],
        ['GET', 'order/certificate/*', OrderInfo::class, 'show', 'order.info'],
        ['POST', 'order/certificate/*/reissue', Ordering::class, 'reissue', 'order.reissue'],
        ['GET', 'order/certificate/*/reissue', OrderInfo::class, 'reissues', 'order.reissue_list'],
        ['PUT', 'order/certificate/*/resend-emails', Validation::class, 'resendOrderEmails', 'order.resend_emails'],
        ['PUT', 'order/certificate/*/check-dcv', Validation::class, 'checkOrder', 'order.check_dcv'],
        ['PUT', 'order/certificate/*/dcv-method', Validation::class, 'changeOrderMethod', 'order.dcv_method'],
        ['PUT', 'order/certificate/*/dcv-random-value', Validation::class, 'orderRandomValue', 'order.dcv_random_value'],
        ['PUT', 'order/certificate/*/status', Requests::class, 'updateOrderStatus', 'order.status'],
        ['PUT', 'order/certificate/*/revoke', Requests::class, 'revokeOrder', 'order.revoke'],
        ['POST', 'order/certificate/*/csr', Ordering::class, 'updateCsr', 'order.csr'],
        ['GET', 'order/certificate/*/validation', OrderInfo::class, 'validation', 'order.validation'],

        ['GET', 'certificate/download/order/*', Certificates::class, 'downloadByOrder', 'certificate.download'],
        ['GET', 'certificate/download/order/*/format/*', Certificates::class, 'downloadByOrder', 'certificate.download'],
        ['GET', 'certificate/*/download/platform', Certificates::class, 'downloadForPlatform', 'certificate.download'],
        ['GET', 'certificate/*/download/platform/*', Certificates::class, 'downloadForPlatform', 'certificate.download'],
        ['GET', 'certificate/*/download/format/*', Certificates::class, 'downloadInFormat', 'certificate.download'],
        ['GET', 'certificate/*/chain', Certificates::class, 'chain', 'certificate.chain'],
        ['PUT', 'certificate/*/revoke', Requests::class, 'revokeCertificate', 'certificate.revoke'],

        ['GET', 'request', Requests::class, 'index', 'request.list'],
        ['GET', 'request/*', Requests::class, 'show', 'request.info'],
        ['PUT', 'request/*/status', Requests::class, 'updateStatus', 'request.status'],

        ['GET', 'organization', Organizations::class, 'index', 'organization.list'],
        ['POST', 'organization', Organizations::class, 'create', 'organization.create'],
        ['GET', 'organization/*', Organizations::class, 'show', 'organization.info'],
        ['GET', 'organization/*/validation', Organizations::class, 'validation', 'organization.validation'],
        ['POST', 'organization/*/validation', Organizations::class, 'submit', 'organization.submit'],

        ['GET', 'domain/*', Validation::class, 'domain', 'domain.info'],
        ['POST', 'domain/*/dcv/token', Validation::class, 'newDomainToken', 'domain.dcv_token'],
        ['PUT', 'domain/*/dcv/method', Validation::class, 'changeDomainMethod', 'domain.dcv_method'],
        ['PUT', 'domain/*/dcv/validate-token', Validation::class, 'checkDomain', 'domain.check_dcv'],
        ['GET', 'domain/*/dcv/emails', Validation::class, 'domainEmails', 'domain.emails'],
        ['PUT', 'domain/*/dcv/emails', Validation::class, 'resendDomainEmails', 'domain.resend_emails'],

        ['GET', 'product', Catalog::class, 'index', 'product.list'],
        ['GET', 'product/*', Catalog::class, 'show', 'product.info'],
    ];

    private Services $app;

    public function __construct(Services $app)
    {
        $this->app = $app;
    }

    public function handle(Request $request): Response
    {
        try {
            $key = $request->header('X-DC-DEVKEY');
            $this->app->operation->actorName = Secrets::mask($key);
            [$class, $method, $arguments] = $this->route($request);
            $this->authenticate($key);
            return $this->app->db->transaction(function () use ($request, $class, $method, $arguments): Response {
                return (new $class($this->app, $request, $this->app->operation->actorName))->$method(...$arguments);
            });
        } catch (ApiError $e) {
            $this->app->operation->result = $e->errors[0]['code'];
            return Response::json(['errors' => $e->errors], $e->status);
        } catch (Throwable $e) {
            error_log("certmock: $e");
            $this->app->operation->result = 'exception';
            $message = "Mock server error: {$e->getMessage()}";
            return Response::json(['errors' => [['code' => 'internal_server_error', 'message' => $message]]], 500);
        }
    }

    /** @return array{0:string, 1:string, 2:array<int,string>} [クラス, 処理, 引数] */
    private function route(Request $request): array
    {
        $segments = explode('/', trim($request->path, '/'));
        foreach (self::ROUTES as [$method, $pattern, $class, $handler, $action]) {
            $expected = explode('/', $pattern);
            if ($method !== $request->method || count($expected) !== count($segments)) {
                continue;
            }
            $arguments = [];
            foreach ($expected as $i => $segment) {
                if ($segment === '*') {
                    $arguments[] = $segments[$i];
                } elseif ($segment !== $segments[$i]) {
                    continue 2;
                }
            }
            $this->app->operation->action = $action;
            return [$class, $handler, $arguments];
        }
        throw ApiError::notFound('route');
    }

    private function authenticate(string $key): void
    {
        $hash = $this->app->settings->get('digicert_api_key_hash');
        if ($key === '' || ($hash !== '' && !Secrets::verify($key, $hash))) {
            throw new ApiError(401, 'access_denied|invalid_api_key', 'The API key is missing or invalid.');
        }
    }
}
