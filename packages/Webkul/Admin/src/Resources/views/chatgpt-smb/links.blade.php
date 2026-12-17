{{--
    ChatGPT-Enterprise-SMB: the signup links (Geekspeaker fork). App\Http\Controllers\ChatgptSmbController.
    Text from the database sits inside v-pre, so the page's Vue app never compiles it as a template.
--}}
<x-admin::layouts>
    <x-slot:title>
        Signup links
    </x-slot>

    @php
        $inputClass = 'rounded border border-gray-300 px-2.5 py-1.5 text-sm font-normal text-gray-800 transition-all hover:border-gray-400 focus:border-gray-400 dark:border-gray-800 dark:bg-gray-900 dark:text-gray-300 dark:hover:border-gray-400 dark:focus:border-gray-400';
        $canManageLinks = bouncer()->hasPermission('chatgpt_smb.links');
        $tabs = ['' => 'All', 'unused' => 'Unused', 'shared' => 'Shared', 'redeemed' => 'Redeemed'];
    @endphp

    <div class="flex flex-col gap-4">
        <!-- Header -->
        <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm dark:border-gray-800 dark:bg-gray-900 dark:text-gray-300">
            <div class="flex flex-col gap-1">
                <div class="text-xl font-bold dark:text-white">
                    Signup links
                </div>

                <div class="text-gray-600 dark:text-gray-300">
                    {{ $totals['total'] }} links: {{ $totals['unused'] }} unused, {{ $totals['shared'] }} shared, {{ $totals['redeemed'] }} redeemed.
                    Subscribed accounts: {{ $stats['subscribed_accounts'] }}. Seats bought: {{ $stats['seats_bought'] }}.
                </div>
            </div>

            <div class="flex items-center gap-x-2.5">
                <a
                    href="{{ route('admin.chatgpt_smb.leads') }}"
                    class="secondary-button"
                >
                    Leads
                </a>

                <a
                    href="{{ route('admin.chatgpt_smb.links.export') }}"
                    class="primary-button"
                >
                    Download CSV
                </a>
            </div>
        </div>

        <!-- Filters -->
        <div
            class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm dark:border-gray-800 dark:bg-gray-900 dark:text-gray-300"
            v-pre
        >
            <div class="flex flex-wrap gap-2">
                @foreach ($tabs as $value => $label)
                    <a
                        href="{{ route('admin.chatgpt_smb.links.index', array_filter(['status' => $value, 'q' => $search])) }}"
                        class="{{ ($status ?? '') === $value ? 'primary-button' : 'secondary-button' }}"
                    >
                        {{ $label }}
                    </a>
                @endforeach
            </div>

            <form
                method="GET"
                action="{{ route('admin.chatgpt_smb.links.index') }}"
                class="flex items-center gap-2"
            >
                @if ($status)
                    <input type="hidden" name="status" value="{{ $status }}">
                @endif

                <input
                    type="text"
                    name="q"
                    value="{{ $search }}"
                    placeholder="Search links, names and leads"
                    class="{{ $inputClass }}"
                >

                <button type="submit" class="secondary-button">
                    Search
                </button>
            </form>
        </div>

        <!-- Links -->
        <div
            class="overflow-x-auto rounded-lg border border-gray-300 bg-white dark:border-gray-800 dark:bg-gray-900"
            v-pre
        >
            <table class="w-full text-left text-sm text-gray-600 dark:text-gray-300">
                <thead>
                    <tr class="border-b bg-gray-50 dark:border-gray-800 dark:bg-gray-900">
                        <th class="px-4 py-2.5 font-semibold">Link</th>
                        <th class="px-4 py-2.5 font-semibold">Status</th>
                        <th class="px-4 py-2.5 font-semibold">Shared</th>
                        <th class="px-4 py-2.5 font-semibold">Shared with</th>
                        <th class="px-4 py-2.5 font-semibold">Redeemed</th>
                        <th class="px-4 py-2.5 font-semibold"></th>
                    </tr>
                </thead>

                <tbody>
                    @forelse ($links as $link)
                        <tr class="border-b dark:border-gray-800">
                            <td class="break-all px-4 py-2">{{ $link->url }}</td>

                            <td class="px-4 py-2">{{ ucfirst($link->status) }}</td>

                            <td class="whitespace-nowrap px-4 py-2">{{ $link->shared_at }}</td>

                            <td class="px-4 py-2">
                                @if ($link->lead_id && $link->lead_title !== null)
                                    <a
                                        href="{{ route('admin.leads.view', $link->lead_id) }}"
                                        class="text-brandColor hover:underline"
                                    >
                                        {{ $link->lead_title }}
                                    </a>
                                @else
                                    {{ $link->shared_with ?? $link->customer_name }}
                                @endif
                            </td>

                            <td class="whitespace-nowrap px-4 py-2">{{ $link->redeemed_at }}</td>

                            <td class="px-4 py-2">
                                @if ($link->status === 'shared' && $canManageLinks)
                                    <div class="flex flex-wrap items-center gap-2">
                                        <form
                                            method="POST"
                                            action="{{ route('admin.chatgpt_smb.links.redeem', $link->id) }}"
                                            class="flex items-center gap-2"
                                        >
                                            @csrf

                                            <input
                                                type="date"
                                                name="redeemed_at"
                                                value="{{ now()->toDateString() }}"
                                                aria-label="Redeemed on"
                                                class="{{ $inputClass }}"
                                            >

                                            <button type="submit" class="secondary-button">
                                                Mark redeemed
                                            </button>
                                        </form>

                                        @if ($link->lead_id)
                                            <form
                                                method="POST"
                                                action="{{ route('admin.chatgpt_smb.links.release', $link->id) }}"
                                                onsubmit="return confirm('Put this link back as unused?')"
                                            >
                                                @csrf

                                                <button type="submit" class="secondary-button">
                                                    Release
                                                </button>
                                            </form>
                                        @endif
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="px-4 py-4">
                                No links here.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($links->hasPages())
            <div
                class="flex items-center justify-between text-sm text-gray-600 dark:text-gray-300"
                v-pre
            >
                <span>Page {{ $links->currentPage() }} of {{ $links->lastPage() }}</span>

                <div class="flex gap-2">
                    @if ($links->previousPageUrl())
                        <a href="{{ $links->previousPageUrl() }}" class="secondary-button">Previous</a>
                    @endif

                    @if ($links->nextPageUrl())
                        <a href="{{ $links->nextPageUrl() }}" class="secondary-button">Next</a>
                    @endif
                </div>
            </div>
        @endif
    </div>
</x-admin::layouts>
