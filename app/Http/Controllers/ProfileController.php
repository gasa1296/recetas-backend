<?php

namespace App\Http\Controllers;

use App\Contracts\CertificateManagerInterface;
use App\Http\Requests\ProfileRequest;
use App\Http\Resources\ProfileResource;
use App\Services\Audit\AuditLoggerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProfileController extends Controller
{
    public function index(): JsonResponse
    {
        $user = auth()->user();
        $user->load(['rooms', 'specialty']);

        return $this->success(
            __('messages.operation_success'),
            new ProfileResource($user),
        );
    }

    public function update(ProfileRequest $request): JsonResponse
    {
        $inputs = $request->validated();
        $user = auth()->user();

        $specialtyData = $inputs['specialty'] ?? null;
        $passwordChanged = ! empty($inputs['password']);
        unset($inputs['specialty'], $inputs['current_password']);

        if (! $passwordChanged) {
            unset($inputs['password']);
        }

        $user->update($inputs);

        if ($passwordChanged) {
            $currentTokenId = $user->currentAccessToken()?->id;
            $user->tokens()
                ->when($currentTokenId, fn ($q) => $q->where('id', '!=', $currentTokenId))
                ->delete();
        }

        if ($specialtyData) {
            if ($user->specialty) {
                $user->specialty->update($specialtyData);
            } else {
                $user->specialty()->create($specialtyData);
            }
        }

        $user->load(['rooms', 'specialty']);

        return $this->success(
            __('messages.operation_success'),
            new ProfileResource($user),
        );
    }

    public function destroy(
        Request $request,
        CertificateManagerInterface $certificateManager,
        AuditLoggerService $auditLogger,
    ): JsonResponse {
        $request->validate([
            'current_password' => ['required', 'string', 'current_password'],
        ]);

        $user = auth()->user();
        $user->loadMissing(['rooms', 'specialty']);
        $auditLogger->log('profile.deleted', $user, [
            'email' => $user->email,
        ], $user);
        $user->tokens()->delete();
        $certificateManager->deleteForUser($user);
        $user->forceFill([
            'certificate_path' => null,
            'certificate_key_path' => null,
            'certificate_expires_at' => null,
        ])->save();
        $user->delete();

        return $this->success(
            __('messages.operation_success'),
            new ProfileResource($user),
        );
    }
}
