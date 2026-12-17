{{--
    ChatGPT-Enterprise-SMB (Geekspeaker fork): the lead's signup link, on section leads only.
    Actions: App\Http\Controllers\ChatgptSmbController. Text from the database sits inside
    v-pre, so the page's Vue app never compiles it as a template.
--}}
@if (\App\Support\ChatgptLinks::isSectionLead($lead))
    @php
        $signupLink = \App\Support\ChatgptLinks::forLead($lead->id);
        $unusedLinks = $signupLink ? 0 : \App\Support\ChatgptLinks::unusedCount();
        $canManageLinks = bouncer()->hasPermission('chatgpt_smb.links');
        $inputClass = 'rounded border border-gray-300 px-2.5 py-1.5 text-sm font-normal text-gray-800 transition-all hover:border-gray-400 focus:border-gray-400 dark:border-gray-800 dark:bg-gray-900 dark:text-gray-300 dark:hover:border-gray-400 dark:focus:border-gray-400';

        $linkLine = '';

        if ($signupLink) {
            $linkLine = ucfirst($signupLink->status);

            if ($signupLink->shared_at) {
                $linkLine .= ', shared '.$signupLink->shared_at;
            }

            if ($signupLink->redeemed_at) {
                $linkLine .= ', redeemed '.$signupLink->redeemed_at;
            }
        }
    @endphp

    <div
        class="flex w-full flex-col gap-2 border-b border-gray-300 p-4 text-sm dark:border-gray-800 dark:text-gray-300"
        v-pre
    >
        <h4 class="font-semibold dark:text-white">
            Signup link
        </h4>

        @if ($signupLink)
            <p class="break-all dark:text-white">{{ $signupLink->url }}</p>

            <p class="text-gray-600 dark:text-gray-300">{{ $linkLine }}</p>

            @if ($signupLink->status === 'shared' && $canManageLinks)
                <form
                    method="POST"
                    action="{{ route('admin.chatgpt_smb.links.redeem', $signupLink->id) }}"
                    class="flex flex-wrap items-end gap-2"
                >
                    @csrf

                    <label class="flex flex-col gap-1">
                        <span class="text-gray-600 dark:text-gray-300">Redeemed on</span>

                        <input
                            type="date"
                            name="redeemed_at"
                            value="{{ now()->toDateString() }}"
                            class="{{ $inputClass }}"
                        >
                    </label>

                    <label class="flex flex-col gap-1">
                        <span class="text-gray-600 dark:text-gray-300">Seats bought</span>

                        <input
                            type="number"
                            name="seats"
                            min="0"
                            max="100000"
                            class="w-24 {{ $inputClass }}"
                        >
                    </label>

                    <button type="submit" class="secondary-button">
                        Mark redeemed
                    </button>
                </form>

                <form
                    method="POST"
                    action="{{ route('admin.chatgpt_smb.links.release', $signupLink->id) }}"
                    onsubmit="return confirm('Put this link back as unused?')"
                >
                    @csrf

                    <button type="submit" class="secondary-button">
                        Release
                    </button>
                </form>
            @endif
        @else
            <p class="text-gray-600 dark:text-gray-300">
                No link yet. {{ $unusedLinks }} unused left.
            </p>

            @if ($canManageLinks && $unusedLinks > 0)
                <form
                    method="POST"
                    action="{{ route('admin.chatgpt_smb.links.give', $lead->id) }}"
                >
                    @csrf

                    <button type="submit" class="primary-button">
                        Give the next unused link
                    </button>
                </form>
            @endif
        @endif
    </div>
@endif
