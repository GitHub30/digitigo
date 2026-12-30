<?php
declare(strict_types=1);

namespace CertMock;

use CertMock\Http\Request;
use CertMock\Http\Response;
use Throwable;

/** モックの入口。管理画面を除き、リクエストを記録して、パスに応じて Sectigo と DigiCert の API に振り分ける。 */
final class App
{
    public static function run(): void
    {
        $request = Request::capture();
        if (Admin\App::matches($request)) {
            $response = (new Admin\App($request))->handle();
        } elseif ($request->path === '/' && in_array($request->method, ['GET', 'HEAD'], true)) {
            $response = self::help($request->baseUrl());
        } else {
            $response = self::handle($request);
        }
        $response->send();
    }

    private static function handle(Request $request): Response
    {
        $startedAt = microtime(true);
        $isSectigo = Sectigo\Api::matches($request->path);
        $operation = new Operation('api');
        $app = null;
        try {
            $app = new Services($operation);
            $operation->httpLogId = $app->log->begin($request, $isSectigo ? 'sectigo' : 'digicert');
            $app->orders->advance();
            $response = ($isSectigo ? new Sectigo\Api($app) : new Digicert\Api($app))->handle($request);
        } catch (Throwable $e) {
            error_log("certmock: $e");
            $operation->result = 'exception';
            $response = Response::text("Mock server error: {$e->getMessage()}\n", 500);
        }
        if ($app !== null && $operation->httpLogId !== null) {
            try {
                $app->log->finish($operation, $response, $startedAt);
            } catch (Throwable $e) {
                // 注文などの処理は済んでいるので、記録できなくても結果は返す
                error_log("certmock: $e");
            }
        }
        return $response;
    }

    private static function help(string $base): Response
    {
        return Response::text(<<<TEXT
            DigiCert / Sectigo API mock server

            Replace the production base URL with this one:

              https://www.digicert.com/services/v2          -> $base
              https://secure.trust-provider.com/products    -> $base

            Examples:

              POST $base/!AutoApplySSL
              POST $base/download/CollectSSL
              POST $base/order/certificate/ssl_basic
              GET  $base/order/certificate/{order_id}

            Open the admin page to see the request logs and control the orders:

              $base/admin

            TEXT);
    }
}
