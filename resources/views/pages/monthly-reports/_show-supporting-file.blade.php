{{-- One supporting file row in _show-supporting-files.blade.php: its name with the protected download link, its kind and, while the report is a draft, delete. Needs $file. --}}
<div class="flex items-center gap-2" data-supporting-file="{{ $file['id'] }}" wire:key="supporting-file-{{ $file['id'] }}">
    <flux:icon.paper-clip variant="micro" class="size-3.5 shrink-0 text-secondary-medium dark:text-ink-muted" aria-hidden="true" />
    <a
        href="{{ $file['url'] }}"
        class="min-w-0 truncate text-sm font-medium underline hover:text-primary dark:hover:text-brand-text"
        title="{{ $file['name'] }}"
        aria-label="{{ __('monthly_reports.download_name', ['name' => $file['name']]) }}"
        dir="auto"
    >{{ $file['name'] }}</a>
    <span class="shrink-0 text-xs text-secondary-medium dark:text-ink-muted" dir="auto">{{ $file['type'] }}</span>
    @if ($this->report->status === \App\Enums\MonthlyReportStatus::Draft && $this->abilities['update'])
        <button
            type="button"
            wire:click="confirmDeleteFile({{ $file['id'] }})"
            class="ms-auto shrink-0 rounded p-1 text-secondary-medium hover:text-status-critical focus-visible:outline-2 focus-visible:outline-secondary-medium dark:text-ink-muted"
            aria-label="{{ __('monthly_reports.delete_file_name', ['name' => $file['name']]) }}"
        >
            <flux:icon.trash variant="micro" class="size-3.5" aria-hidden="true" />
        </button>
    @endif
</div>
