<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\PerfilUsuario;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AuthController extends Controller
{
    const TOKEN = 'mobile-app';

    /** La sesión de la app vence a los 30 días; después la app pide iniciar sesión otra vez. */
    const DIAS_SESION = 30;

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email'    => 'required|email',
            'password' => 'required|string',
        ], [
            'email.required'    => 'El correo es obligatorio.',
            'email.email'       => 'El correo no tiene un formato válido.',
            'password.required' => 'La contraseña es obligatoria.',
        ]);

        if (! Auth::attempt($credentials)) {
            return response()->json([
                'success' => false,
                'message' => 'Correo o contraseña incorrectos.',
            ], 401);
        }

        $user = Auth::user();

        if (! $user->is_active) {
            Auth::logout();
            return response()->json([
                'success' => false,
                'message' => 'Tu cuenta está desactivada. Contacta a secretaría para más información.',
            ], 403);
        }

        // Misma regla que el sistema: Super Admin nunca; el Administrador solo si está matriculado
        if (! PerfilUsuario::esEstudiante($user)) {
            Auth::logout();
            return response()->json([
                'success' => false,
                'message' => 'No tienes acceso al portal estudiantil.',
            ], 403);
        }

        // Una sola sesión de la app por estudiante: la anterior se cierra
        $user->tokens()->where('name', self::TOKEN)->delete();

        $expira = now()->addDays(self::DIAS_SESION);
        $token  = $user->createToken(self::TOKEN, ['*'], $expira)->plainTextToken;

        return response()->json([
            'success' => true,
            'token'   => $token,
            'expira_en' => $expira->toIso8601String(),
            'user'    => [
                'id'         => $user->id,
                'name'       => $user->name,
                'first_name' => $user->first_name,
                'last_name'  => $user->last_name,
                'email'      => $user->email,
                'cedula'     => $user->cedula,
            ],
        ]);
    }

    public function logout(Request $request)
    {
        // Opcional: el token push del celular, para que deje de recibir notificaciones del estudiante
        $tokenPush = $request->input('token_push');
        if (is_string($tokenPush) && $tokenPush !== '' && strlen($tokenPush) <= 512) {
            \App\Services\Push\PushService::quitarDispositivo($request->user(), $tokenPush);
        }

        $request->user()->currentAccessToken()->delete();

        return response()->json([
            'success' => true,
            'message' => 'Sesión cerrada correctamente.',
        ]);
    }

    public function me(Request $request)
    {
        $user = $request->user();

        return response()->json([
            'success' => true,
            'data' => [
                'id'         => $user->id,
                'name'       => $user->name,
                'first_name' => $user->first_name,
                'last_name'  => $user->last_name,
                'email'      => $user->email,
                'cedula'     => $user->cedula,
                'is_active'  => $user->is_active,
            ],
        ]);
    }
}
