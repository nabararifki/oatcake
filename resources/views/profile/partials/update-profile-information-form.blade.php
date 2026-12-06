<section>
    <header>
        <h2 class="text-lg font-medium text-ink">
            {{ __('Profile Information') }}
        </h2>

        <p class="mt-1 text-sm text-ink-muted">
            {{ __("Update your account's profile information and email address.") }}
        </p>
    </header>

    <form id="profile-update-form" method="post" action="{{ route('profile.update') }}" enctype="multipart/form-data" class="mt-6 space-y-6">
        @csrf
        @method('patch')

        <div>
            <x-input-label for="avatar" :value="__('common.profile_avatar_label')" />
            <div class="mt-2 flex items-center gap-4">
                @if ($user->avatar_src)
                    <img id="profile-avatar-preview"
                         src="{{ $user->avatar_src }}"
                         alt="{{ $user->name }}"
                         class="h-14 w-14 rounded-full object-cover border border-line bg-surface shrink-0 shadow-xs" />
                @else
                    <div class="h-14 w-14 rounded-full flex items-center justify-center text-lg font-bold bg-brand text-[var(--color-brand-fg,#ffffff)] shrink-0 shadow-xs">
                        {{ strtoupper(substr($user->name ?? 'U', 0, 1)) }}
                    </div>
                @endif
                <div class="min-w-0 flex-1 space-y-1.5">
                    <div class="flex flex-wrap items-center gap-2">
                        <input id="avatar"
                               name="avatar"
                               type="file"
                               accept="image/*"
                               class="block flex-1 min-w-[180px] text-xs text-ink-muted file:mr-3 file:py-2 file:px-3.5 file:rounded-xl file:border file:border-line file:text-xs file:font-semibold file:bg-surface-muted file:text-ink hover:file:bg-surface cursor-pointer" />
                        <label for="avatar-camera"
                               class="inline-flex items-center gap-1.5 px-3 py-2 rounded-xl border border-line bg-surface-muted hover:bg-surface text-xs font-semibold text-ink transition-colors cursor-pointer shrink-0">
                            <svg class="w-4 h-4 text-brand" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M6.827 6.175A2.31 2.31 0 015.186 7.23c-.38.054-.757.112-1.134.175C2.999 7.58 2.25 8.507 2.25 9.574V18a2.25 2.25 0 002.25 2.25h15A2.25 2.25 0 0021.75 18V9.574c0-1.067-.75-1.994-1.802-2.169a47.865 47.865 0 00-1.134-.175 2.31 2.31 0 01-1.64-1.055l-.822-1.316a2.192 2.192 0 00-1.736-1.039 48.774 48.774 0 00-5.232 0 2.192 2.192 0 00-1.736 1.039l-.821 1.316z" />
                                <path d="M16.5 12.75a4.5 4.5 0 11-9 0 4.5 4.5 0 019 0z" />
                            </svg>
                            <span>{{ __('common.cropper_btn_take_photo') }}</span>
                        </label>
                        <input id="avatar-camera"
                               type="file"
                               accept="image/*"
                               capture="user"
                               class="hidden" />
                    </div>
                    <input id="avatar-cropped-base64" name="avatar_cropped" type="hidden" value="" />
                    <p class="text-2xs text-ink-muted">{{ __('common.profile_avatar_hint') }}</p>
                </div>
            </div>
            <x-input-error class="mt-2" :messages="$errors->get('avatar')" />
            <x-input-error class="mt-1" :messages="$errors->get('avatar_cropped')" />
        </div>

        <div>
            <x-input-label for="name" :value="__('Name')" />
            <x-text-input id="name" name="name" type="text" class="mt-1 block w-full" :value="old('name', $user->name)" required autofocus autocomplete="name" />
            <x-input-error class="mt-2" :messages="$errors->get('name')" />
        </div>

        <div>
            <x-input-label for="email" :value="__('Email')" />
            <x-text-input id="email" name="email" type="email" class="mt-1 block w-full" :value="old('email', $user->email)" required autocomplete="username" />
            <x-input-error class="mt-2" :messages="$errors->get('email')" />
        </div>

        @php
            $effectiveUserThemeColor = old('theme_color', $user->theme_color ?? $user->company?->theme_color ?? \App\Support\Accent::DEFAULT_BRAND_HEX);
        @endphp
        <div class="pt-2 border-t border-line" x-data="{ color: '{{ $effectiveUserThemeColor }}' }">
            <x-input-label for="theme_color" :value="__('common.profile_theme_color_label')" />
            <div class="mt-2 flex flex-wrap items-center gap-3">
                <input id="theme_color"
                       name="theme_color"
                       type="color"
                       x-model="color"
                       value="{{ $effectiveUserThemeColor }}"
                       class="h-10 w-14 rounded-xl border border-line bg-surface p-1 cursor-pointer focus:outline-none focus:ring-2 focus:ring-brand" />
                <span class="inline-flex items-center gap-2 rounded-xl border border-line bg-surface-muted px-3 py-1.5 text-xs font-mono font-semibold text-ink">
                    <span class="h-3 w-3 rounded-full border border-line" :style="`background-color: ${color};`"></span>
                    <span x-text="color.toUpperCase()"></span>
                </span>
                @if ($user->theme_color)
                    <label class="inline-flex items-center gap-2 text-xs text-ink-muted cursor-pointer">
                        <input type="checkbox"
                               name="reset_theme_color"
                               value="1"
                               class="rounded border-line-strong bg-canvas text-brand focus:ring-brand" />
                        <span>{{ __('common.theme_color_reset_to_company') }}</span>
                    </label>
                @endif
            </div>
            <p class="mt-1.5 text-2xs text-ink-muted">{{ __('common.profile_theme_color_hint') }}</p>
            <x-input-error class="mt-2" :messages="$errors->get('theme_color')" />
        </div>

        <div class="pt-2 border-t border-line">
            <x-input-label for="signature" :value="__('common.profile_signature_label')" />
            <div class="mt-2 space-y-3">
                <div class="rounded-xl border border-dashed border-line bg-surface-muted p-3 flex items-center justify-center min-h-[72px]">
                    <img id="profile-signature-preview"
                         src="{{ $user->signature_src ?? '' }}"
                         alt="{{ $user->name }}"
                         class="max-h-20 w-auto object-contain {{ $user->signature_src ? '' : 'hidden' }}" />
                    @if (! $user->signature_src)
                        <span class="text-xs text-ink-muted">{{ __('common.profile_signature_empty') }}</span>
                    @endif
                </div>
                <input id="signature"
                       name="signature"
                       type="file"
                       accept="image/png,image/*"
                       class="block w-full text-xs text-ink-muted file:mr-3 file:py-2 file:px-3.5 file:rounded-xl file:border file:border-line file:text-xs file:font-semibold file:bg-surface-muted file:text-ink hover:file:bg-surface cursor-pointer" />
                <input id="signature-cropped-base64" name="signature_cropped" type="hidden" value="" />
                <p class="text-2xs text-ink-muted">{{ __('common.profile_signature_hint') }}</p>
            </div>
            <x-input-error class="mt-2" :messages="$errors->get('signature')" />
            <x-input-error class="mt-1" :messages="$errors->get('signature_cropped')" />
        </div>

        <div class="flex items-center gap-4">
            <x-primary-button>{{ __('Save') }}</x-primary-button>

            @if (session('status') === 'profile-updated')
                <p
                    x-data="{ show: true }"
                    x-show="show"
                    x-transition
                    x-init="setTimeout(() => show = false, 2000)"
                    class="text-sm text-ink-muted"
                >{{ __('Saved.') }}</p>
            @endif
        </div>
    </form>

    <x-ui.image-cropper-modal
        name="avatar-cropper-modal"
        :title="__('common.cropper_title_avatar')"
        :hint="__('common.cropper_hint_avatar')"
        input-id="avatar"
        camera-input-id="avatar-camera"
        hidden-input-id="avatar-cropped-base64"
        form-id="profile-update-form"
        preview-id="profile-avatar-preview"
        aspect-ratio="1"
        :allow-ratio-toggle="false"
    />

    <x-ui.image-cropper-modal
        name="signature-cropper-modal"
        :title="__('common.cropper_title_signature')"
        :hint="__('common.cropper_hint_signature')"
        input-id="signature"
        hidden-input-id="signature-cropped-base64"
        form-id="profile-update-form"
        preview-id="profile-signature-preview"
        aspect-ratio="free"
        :allow-ratio-toggle="false"
        :preserve-png="true"
        :force-png="true"
    />
</section>
