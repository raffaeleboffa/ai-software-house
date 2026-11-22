<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Csrf;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\AuthService;

final class AuthController
{
    public function csrf(Request $request, array $params): Response
    {
        return Response::json(['csrf_token' => Csrf::token()]);
    }

    public function login(Request $request, array $params): Response
    {
        $data = $request->json();
        $login = $data['login'] ?? null;
        $password = $data['password'] ?? null;

        $errors = [];
        if (!is_string($login) || trim($login) === '' || mb_strlen($login) > 190) {
            $errors['login'] = 'Campo obbligatorio (max 190 caratteri).';
        }
        if (!is_string($password) || $password === '' || strlen($password) > 1024) {
            $errors['password'] = 'Campo obbligatorio.';
        }
        if ($errors !== []) {
            throw new HttpException(422, 'Dati non validi.', 'VALIDATION_FAILED', 'VALIDATION_ERROR', [], $errors);
        }

        $user = (new AuthService())->attempt($login, $password, $request->ip);
        return Response::json(['user' => $user, 'csrf_token' => Csrf::token()]);
    }

    public function logout(Request $request, array $params): Response
    {
        (new AuthService())->logout();
        return Response::json(['ok' => true, 'csrf_token' => Csrf::token()]);
    }

    public function password(Request $request, array $params): Response
    {
        $in = $request->json();
        (new AuthService())->changePassword(
            (int) $request->attributes['user']['id'],
            is_string($in['current_password'] ?? null) ? $in['current_password'] : '',
            is_string($in['new_password'] ?? null) ? $in['new_password'] : ''
        );
        return Response::json(['ok' => true]);
    }

    public function me(Request $request, array $params): Response
    {
        return Response::json(['user' => $request->attributes['user']]);
    }
}
