<x-action-section>
    <x-slot name="title">
        {{ __('Your data') }}
    </x-slot>

    <x-slot name="description">
        {{ __('Download a copy of the personal information Dot.Auction holds about you.') }}
    </x-slot>

    <x-slot name="content">
        <div class="max-w-xl text-sm text-gray-600 dark:text-gray-400">
            {{ __('One file with your account details, bids, watchlist, listings, sales and purchases, the payments you started and your notifications. People on the other side of a sale appear by role only.') }}
        </div>

        <div class="mt-5">
            <a href="{{ route('account.export') }}" download
               class="inline-flex items-center rounded-md border border-gray-300 bg-white px-4 py-2 text-sm font-semibold text-gray-700 shadow-sm hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 focus-visible:ring-offset-2 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700">
                {{ __('Download my data (JSON)') }}
            </a>
        </div>
    </x-slot>
</x-action-section>
