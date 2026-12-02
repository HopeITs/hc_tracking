{{--
    The "Requests and comments" fold of the template page (Task 1.6), shown
    first on the Build tab. A center manager asks the MEAL Manager for a
    change (what and why); the MEAL Manager marks a request done or declines
    it with a reply; the program manager and the MEAL Manager comment. A MEAL
    officer or anyone else reads without a form. Expects $template and
    $canManageTemplate.
--}}
@php
    $talkRequests = $this->talkRequests;
    $talkComments = $this->talkComments;
    $openRequests = $talkRequests->filter(fn ($request): bool => $request->isOpen())->count();
    $dateFormat = __('formats.date');
@endphp

<details id="talk" class="group rounded-panel border border-panel-border bg-white shadow-card dark:bg-surface-1 dark:shadow-raised" @if ($openRequests > 0) open @endif wire:ignore.self data-section="talk" data-test="template-talk">
    <summary class="flex min-h-12 cursor-pointer list-none items-center gap-2 px-4 py-3 focus-visible:outline-2 focus-visible:outline-secondary-medium [&::-webkit-details-marker]:hidden">
        <flux:icon.chevron-right variant="micro" class="size-4 shrink-0 transition-transform group-open:rotate-90 rtl:-scale-x-100" aria-hidden="true" />
        <span class="text-base font-bold text-secondary-dark dark:text-ink">{{ __('template_talk.talk.title') }}</span>
        @if ($openRequests > 0)
            <span class="inline-flex min-w-6 items-center justify-center rounded-full bg-primary px-2 py-0.5 text-[11px] font-semibold tabular-nums text-white" data-test="template-open-requests" title="{{ trans_choice('template_talk.talk.open_count', $openRequests) }}">{{ $openRequests }}</span>
        @endif
    </summary>

    <div class="grid gap-6 border-t border-panel-border p-4 lg:grid-cols-2">
        <section class="flex min-w-0 flex-col gap-3" aria-labelledby="talk-requests-heading" data-test="template-requests">
            <h2 id="talk-requests-heading" class="text-sm font-bold text-secondary-dark dark:text-ink">{{ __('template_talk.requests.heading') }}</h2>

            @if ($this->canRequestTemplateChange)
                <form wire:submit="sendChangeRequest" class="flex flex-col gap-3 rounded-xl border border-secondary-soft p-3 dark:border-line" data-test="template-request-form">
                    <p class="text-sm text-secondary-medium dark:text-ink-muted">{{ __('template_talk.requests.help') }}</p>
                    <x-ui.form-textarea wire:model="changeRequestBody" :label="__('template_talk.requests.body_label')" maxlength="1000" required />
                    <x-ui.form-textarea wire:model="changeRequestReason" :label="__('template_talk.requests.reason_label')" maxlength="1000" required />
                    <div>
                        <x-ui.button tone="primary" size="sm" type="submit" class="min-h-11 md:min-h-9" wire:loading.attr="disabled" wire:target="sendChangeRequest" data-test="template-send-request">
                            {{ __('template_talk.requests.send') }}
                        </x-ui.button>
                    </div>
                </form>
            @endif

            @forelse ($talkRequests as $request)
                <article class="flex flex-col gap-2 rounded-xl border border-secondary-soft p-3 dark:border-line" wire:key="change-request-{{ $request->id }}" data-change-request="{{ $request->id }}">
                    <header class="flex flex-wrap items-center justify-between gap-2">
                        <span class="text-xs font-semibold text-secondary-medium dark:text-ink-muted" dir="auto">{{ __('template_talk.requests.asked_by', ['name' => $request->requester->name, 'date' => $request->created_at?->translatedFormat($dateFormat)]) }}</span>
                        <span @class([
                            'inline-flex shrink-0 items-center rounded-full px-2 py-0.5 text-xs font-semibold',
                            'bg-secondary-soft text-status-critical dark:bg-surface-2' => $request->isOpen(),
                            'bg-secondary-soft text-secondary-dark dark:bg-surface-2 dark:text-ink' => ! $request->isOpen(),
                        ]) data-request-status="{{ $request->status->value }}">{{ $request->status->label() }}</span>
                    </header>
                    <p class="text-sm text-secondary-dark dark:text-ink" dir="auto">{{ $request->body }}</p>
                    <p class="text-sm text-secondary-medium dark:text-ink-muted" dir="auto"><span class="font-semibold">{{ __('template_talk.requests.reason_prefix') }}:</span> {{ $request->reason }}</p>

                    @if ($request->reply !== null)
                        <p class="rounded-lg bg-secondary-soft px-3 py-2 text-sm text-secondary-dark dark:bg-surface-2 dark:text-ink" dir="auto" data-test="template-request-reply"><span class="font-semibold">{{ __('template_talk.requests.reply_prefix') }}:</span> {{ $request->reply }}</p>
                    @endif

                    @if ($canManageTemplate && $request->isOpen())
                        <div class="flex flex-col gap-2">
                            <x-ui.form-textarea wire:model="changeReplies.{{ $request->id }}" :label="__('template_talk.requests.reply_label')" :placeholder="__('template_talk.requests.reply_placeholder')" rows="2" maxlength="1000" />
                            <div class="flex flex-wrap gap-2">
                                <x-ui.button tone="primary" size="sm" icon="check" class="min-h-11 md:min-h-9" wire:click="markChangeDone({{ $request->id }})" wire:target="markChangeDone({{ $request->id }})" wire:loading.attr="disabled" data-test="template-request-done-{{ $request->id }}">
                                    {{ __('template_talk.requests.mark_done') }}
                                </x-ui.button>
                                <x-ui.button tone="secondary" size="sm" class="min-h-11 md:min-h-9" wire:click="declineChange({{ $request->id }})" wire:target="declineChange({{ $request->id }})" wire:loading.attr="disabled" data-test="template-request-decline-{{ $request->id }}">
                                    {{ __('template_talk.requests.decline') }}
                                </x-ui.button>
                            </div>
                        </div>
                    @endif
                </article>
            @empty
                <p class="text-sm italic text-secondary-medium dark:text-ink-muted">{{ __('template_talk.requests.empty') }}</p>
            @endforelse
        </section>

        <section class="flex min-w-0 flex-col gap-3" aria-labelledby="talk-comments-heading" data-test="template-comments">
            <h2 id="talk-comments-heading" class="text-sm font-bold text-secondary-dark dark:text-ink">{{ __('template_talk.comments.heading') }}</h2>

            @if ($this->canCommentOnTemplate)
                <form wire:submit="sendComment" class="flex flex-col gap-3 rounded-xl border border-secondary-soft p-3 dark:border-line" data-test="template-comment-form">
                    <p class="text-sm text-secondary-medium dark:text-ink-muted">{{ __('template_talk.comments.help') }}</p>
                    <x-ui.form-textarea wire:model="commentBody" :label="__('template_talk.comments.body_label')" maxlength="1000" required />
                    <div>
                        <x-ui.button tone="primary" size="sm" type="submit" class="min-h-11 md:min-h-9" wire:loading.attr="disabled" wire:target="sendComment" data-test="template-send-comment">
                            {{ __('template_talk.comments.send') }}
                        </x-ui.button>
                    </div>
                </form>
            @endif

            @forelse ($talkComments as $comment)
                <article class="flex flex-col gap-1 rounded-xl border border-secondary-soft p-3 dark:border-line" wire:key="template-comment-{{ $comment->id }}">
                    <span class="text-xs font-semibold text-secondary-medium dark:text-ink-muted" dir="auto">{{ __('template_talk.requests.asked_by', ['name' => $comment->author->name, 'date' => $comment->created_at?->translatedFormat($dateFormat)]) }}</span>
                    <p class="text-sm text-secondary-dark dark:text-ink" dir="auto">{{ $comment->body }}</p>
                </article>
            @empty
                <p class="text-sm italic text-secondary-medium dark:text-ink-muted">{{ __('template_talk.comments.empty') }}</p>
            @endforelse
        </section>
    </div>
</details>
