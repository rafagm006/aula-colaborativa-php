<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class SessionController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return UserResource::make($request->user())
            ->response()
            ->header('Cache-Control', 'no-store');
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:255'], 'password' => ['required', 'string', 'max:1024']]);
        $user = User::where('email', $data['email'])->first();
        // Public dummy hash keeps the unknown-account path on the password verifier.
        $dummyHash = '$2y$12$eT9goIl.GAnEb5fddANjv.myVFixS25umG0KAfzwy3pP38Moo3iF.';
        $valid = Hash::check($data['password'], $user?->password ?? $dummyHash);
        if (! $user || ! $valid) {
            return response()->json(['message' => 'Credenciales inválidas.'], 401);
        }
        $token = $user->createToken('mobile', ['*'], now()->addDay());

        return response()->json([
            'token' => $token->plainTextToken,
            'expires_at' => $token->accessToken->expires_at,
            'user' => UserResource::make($user)->resolve(),
        ])->header('Cache-Control', 'no-store');
    }

    public function destroy(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['message' => 'Sesión cerrada.']);
    }
}
