<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticatePublicApi
{
    public function handle(Request $request, Closure $next): Response
    {
        $apiKey = trim((string) $request->bearerToken());

        if ($apiKey === '') {
            return response()->json([
                'success' => false,
                'error' => ['code' => 'API_KEY_REQUIRED', 'message' => 'Send your API key using the Authorization: Bearer header.'],
            ], 401);
        }

        $keyHash = hash('sha256', $apiKey);\n        $user = User::where('api_key_hash', $keyHash)->first();\n\n        // One-time compatibility path for keys created before hashed storage.\n        // Successful legacy authentication upgrades the record and erases plaintext.\n        if (!$user) {\n            $user = User::where('api_key', $apiKey)->first();\n            if ($user) {\n                $user->forceFill([\n                    'api_key_hash' => $keyHash,\n                    'api_key' => null,\n                ])->save();\n            }\n        }

        if (!$user) {
            return response()->json([
                'success' => false,
                'error' => ['code' => 'INVALID_API_KEY', 'message' => 'The supplied API key is invalid.'],
            ], 401);
        }

        if (!$user->is_active) {
            return response()->json([
                'success' => false,
                'error' => ['code' => 'ACCOUNT_INACTIVE', 'message' => 'This account is inactive or suspended.'],
            ], 403);
        }

        if (!$user->hasVerifiedEmail()) {
            return response()->json([
                'success' => false,
                'error' => ['code' => 'EMAIL_NOT_VERIFIED', 'message' => 'Verify your email address before using the API.'],
            ], 403);
        }

        $request->attributes->set('public_api_user', $user);
        $request->setUserResolver(fn () => $user);

        return $next($request);
    }
}
