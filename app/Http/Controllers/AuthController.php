<?php

namespace App\Http\Controllers;

use App\Actions\Auth\RegisterMedicAction;
use App\Http\Requests\LoginRequest;
use App\Http\Requests\RegisterRequest;
use App\Http\Resources\LoginResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    public function register(RegisterRequest $request, RegisterMedicAction $registerMedic): JsonResponse
    {
        $user = $registerMedic->execute($request->validated());

        $user->load(['rooms', 'specialty']);
        $token = $user->createToken('auth')->plainTextToken;

        return $this->success(
            __('messages.auth.client_register_success'),
            new LoginResource($user, $token),
            201,
        );
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $inputs = $request->validated();
        if (! Auth::attempt($inputs)) {
            return $this->error(
                __('messages.auth.invalid_credentials'),
                [],
                401,
            );
        }
        $user = auth()->user();
        $user->load(['rooms', 'specialty']);
        $token = $user->createToken('auth')->plainTextToken;

        return $this->success(
            __('messages.auth.client_login_success'),
            new LoginResource($user, $token),
        );
    }

    public function logout(Request $request): JsonResponse
    {
        $user = auth()->user();
        $token = $user?->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        return $this->success(__('messages.auth.client_logout_success'));
    }
}
