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
        $validated = collect($request->validated())->except(['avatar', 'avatar_cropped'])->all();
        $user->fill($validated);

        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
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

        $user->save();

        return Redirect::route('profile.edit')->with('status', 'profile-updated');
    }
}
