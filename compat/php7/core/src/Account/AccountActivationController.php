<?php

declare(strict_types=1);

namespace MuchoCore\Account;

use MuchoCore\Http\Request;
use MuchoCore\Http\Response;
use Throwable;

final class AccountActivationController
{
    private $service;

    public function __construct(AccountActivationService $service)
    {
        $this->service = $service;
    }

    public function handle(Request $request): Response
    {
        try {
            if (strtoupper($request->method) === 'GET') {
                $token = $request->query['token'] ?? '';
                if (!is_string($token) || preg_match('/^[a-f0-9]{64}$/D', $token) !== 1) {
                    return Response::text('-1');
                }
                // Link scanners may perform GET requests. Only an explicit POST activates.
                $html = '<!doctype html><html lang="en"><meta charset="utf-8">'
                    . '<meta name="viewport" content="width=device-width, initial-scale=1">'
                    . '<meta name="referrer" content="no-referrer"><title>Account activation</title>'
                    . '<h1>Activate account</h1><form method="post" action="activate.php">'
                    . '<input type="hidden" name="token" value="' . $token . '">'
                    . '<button type="submit">Activate account</button></form></html>';
                return new Response($html, 200, 'text/html; charset=utf-8');
            }
            if (strtoupper($request->method) !== 'POST') {
                return Response::text('-1');
            }
            return Response::text($this->service->consume($request->postString('token'))
                ? 'Account was successfully activated!' : '-1');
        } catch (Throwable $error) {
            return Response::text('-1');
        }
    }
}
