{{-- The four wizard steps; the current one is red, finished ones are dark grey and can be reopened. --}}
<ol class="grid grid-cols-4 gap-2" data-test="wizard-stepper">
    @foreach ($steps as $index => $name)
        @php
            $number = $index + 1;
            $isCurrent = $number === $step;
            $isDone = $number < $step;
        @endphp
        <li class="min-w-0" data-wizard-step="{{ $number }}" @if ($isCurrent) aria-current="step" @endif>
            <button
                type="button"
                @if ($isDone) wire:click="goToStep({{ $number }})" @else disabled @endif
                @class([
                    'flex w-full min-w-0 flex-col gap-1 border-t-4 pt-2 text-start',
                    'border-primary dark:border-brand' => $isCurrent,
                    'border-secondary-dark dark:border-ink cursor-pointer' => $isDone,
                    'border-secondary-soft dark:border-line' => ! $isCurrent && ! $isDone,
                ])
            >
                <span class="text-xs font-bold tabular-nums text-secondary-medium dark:text-ink-muted">{{ $number }}</span>
                <span @class(['truncate text-sm font-semibold', 'text-secondary-dark dark:text-ink' => $isCurrent || $isDone, 'text-secondary-medium dark:text-ink-muted' => ! $isCurrent && ! $isDone])>{{ __('report_template_wizard.steps.'.$name) }}</span>
            </button>
        </li>
    @endforeach
</ol>
