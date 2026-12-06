<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use App\Services\BrandingMediaService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use Illuminate\View\View;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request): View
    {
        return view('profile.edit', [
            'user' => $request->user(),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request, BrandingMediaService $mediaService): RedirectResponse
    {
        $user = $request->user();
        $validated = collect($request->validated())
            ->except(['avatar', 'avatar_cropped', 'signature', 'signature_cropped', 'theme_color', 'reset_theme_color'])
            ->all();
        $user->fill($validated);

        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }

        if ($request->boolean('reset_theme_color')) {
            $user->theme_color = null;
        } elseif ($request->filled('theme_color')) {
            $user->theme_color = strtolower((string) $request->input('theme_color'));
        }

        if ($request->filled('avatar_cropped')) {
            $user->avatar_path = $mediaService->storeUserAvatar(
                (string) $request->input('avatar_cropped'),
                $user,
                $user->avatar_path
            );
        } elseif ($request->hasFile('avatar')) {
            $user->avatar_path = $mediaService->storeUserAvatar(
                $request->file('avatar'),
                $user,
                $user->avatar_path
            );
        }

        if ($request->filled('signature_cropped')) {
            $user->signature_path = $mediaService->storeUserSignature(
                (string) $request->input('signature_cropped'),
                $user,
                $user->signature_path
            );
        } elseif ($request->hasFile('signature')) {
            $user->signature_path = $mediaService->storeUserSignature(
                $request->file('signature'),
                $user,
                $user->signature_path
            );
        }

        $user->save();

        return Redirect::route('profile.edit')->with('status', 'profile-updated');
    }
}
