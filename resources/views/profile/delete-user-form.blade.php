@php($throughInfoDot ??= false)
@php($signedInRecently ??= false)
<x-action-section>
    <x-slot name="title">
        {{ __('Delete Account') }}
    </x-slot>

    <x-slot name="description">
        {{ __('Close your account and remove your personal details.') }}
    </x-slot>

    <x-slot name="content">
        <div class="max-w-xl text-sm text-gray-600 dark:text-gray-400">
            {{ __('Deleting your account removes your name, email, notifications, watchlist and sign-in, and cannot be undone. Bids you placed and sales you took part in stay on the record for the people on the other side, shown as "Former member". You cannot delete while one of your lots is live or waiting for your decision, while you lead a bid, or while a sale is unpaid or waiting for an operator; the reasons are listed when you try.') }}
        </div>

        <div class="mt-5">
            <x-danger-button wire:click="confirmUserDeletion" wire:loading.attr="disabled">
                {{ __('Delete Account') }}
            </x-danger-button>
        </div>

        <!-- Delete User Confirmation Modal -->
        <x-dialog-modal wire:model.live="confirmingUserDeletion">
            <x-slot name="title">
                {{ __('Delete Account') }}
            </x-slot>

            <x-slot name="content">
                @if ($throughInfoDot)
                    {{ __('Are you sure you want to delete your account? Your personal details are removed and this cannot be undone.') }}

                    @if (! $signedInRecently)
                        <p class="mt-4 text-sm text-gray-600 dark:text-gray-400">
                            {{ __('You sign in through InfoDot, so there is no password here. For your security, sign in again first; you then have :minutes minutes to confirm.', ['minutes' => \App\Livewire\Profile\DeleteUserForm::RECENT_MINUTES]) }}
                        </p>
                        <a href="{{ route('account.reauthenticate') }}" class="mt-3 inline-flex items-center rounded-md border border-gray-300 px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 dark:border-gray-600 dark:text-gray-200 dark:hover:bg-gray-800">
                            {{ __('Sign in again through InfoDot') }}
                        </a>
                    @else
                        <div class="mt-4" x-data="{}" x-on:confirming-delete-user.window="setTimeout(() => $refs.confirmEmail.focus(), 250)">
                            <label for="delete-confirm-email" class="block text-sm text-gray-700 dark:text-gray-300">
                                {{ __('Type your email address, :email, to confirm.', ['email' => auth()->user()->email]) }}
                            </label>
                            <x-input id="delete-confirm-email" type="email" class="mt-1 block w-3/4"
                                        autocomplete="off"
                                        x-ref="confirmEmail"
                                        wire:model="confirmEmail"
                                        wire:keydown.enter="deleteUser" />
                        </div>
                    @endif

                    <x-input-error for="password" class="mt-2" />
                @else
                    {{ __('Are you sure you want to delete your account? Your personal details are removed and this cannot be undone. Enter your password to confirm.') }}

                    <div class="mt-4" x-data="{}" x-on:confirming-delete-user.window="setTimeout(() => $refs.password.focus(), 250)">
                        <x-input type="password" class="mt-1 block w-3/4"
                                    autocomplete="current-password"
                                    placeholder="{{ __('Password') }}"
                                    aria-label="{{ __('Password') }}"
                                    x-ref="password"
                                    wire:model="password"
                                    wire:keydown.enter="deleteUser" />

                        <x-input-error for="password" class="mt-2" />
                    </div>
                @endif
            </x-slot>

            <x-slot name="footer">
                <x-secondary-button wire:click="$toggle('confirmingUserDeletion')" wire:loading.attr="disabled">
                    {{ __('Cancel') }}
                </x-secondary-button>

                <x-danger-button class="ms-3" wire:click="deleteUser" wire:loading.attr="disabled" :disabled="$throughInfoDot && ! $signedInRecently">
                    {{ __('Delete Account') }}
                </x-danger-button>
            </x-slot>
        </x-dialog-modal>
    </x-slot>
</x-action-section>
