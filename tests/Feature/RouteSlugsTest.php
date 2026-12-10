<?php

use App\Models\ProposalLocation;
use App\Models\Task;
use Illuminate\Support\Facades\DB;

test('links to models loaded without their slug read every slug in one query', function () {
    $tasks = Task::factory()->count(3)->create();
    $narrow = Task::query()->select(['id'])->get();

    DB::enableQueryLog();
    $links = $narrow->map(fn (Task $task): string => route('tasks.show', $task));
    $slugQueries = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'slug'));

    expect($slugQueries)->toHaveCount(1)
        ->and($links->all())->toBe($tasks->map(fn (Task $task): string => route('tasks.show', $task))->all());
});

test('a row created after the slugs were read still gets its own slug', function () {
    Task::factory()->create();
    route('tasks.show', Task::query()->select(['id'])->first());

    $later = Task::factory()->create();

    expect(route('tasks.show', Task::query()->select(['id'])->find($later->id)))
        ->toBe(route('tasks.show', $later));
});

test('a row saved without a slug is given one the first time a link to it is built', function () {
    $task = Task::factory()->create();
    DB::table('tasks')->where('id', $task->id)->update(['slug' => null]);

    $link = route('tasks.show', Task::query()->findOrFail($task->id));

    $stored = DB::table('tasks')->where('id', $task->id)->value('slug');

    expect($stored)->not->toBeNull()
        ->and($link)->toBe(route('tasks.show', $stored));
});

test('a narrowly loaded row with a blank slug is given one too, and keeps it', function () {
    $task = Task::factory()->create();
    DB::table('tasks')->where('id', $task->id)->update(['slug' => '']);

    $first = route('tasks.show', Task::query()->select(['id'])->findOrFail($task->id));
    $second = route('tasks.show', Task::query()->findOrFail($task->id));

    expect(DB::table('tasks')->where('id', $task->id)->value('slug'))->not->toBe('')
        ->and($second)->toBe($first);
});

test('a location row links to its card on its proposal page, even when loaded narrowly', function () {
    // 2026-12-09: a row has no slug and no page of its own; it links to the
    // Centers section of its proposal, by the proposal's slug.
    $row = ProposalLocation::factory()->complete()->create();
    $narrow = ProposalLocation::query()->select(['id', 'proposal_id'])->findOrFail($row->id);

    expect($narrow->url())->toBe(route('proposals.show', $row->proposal).'#center-'.$row->id)
        ->and(ProposalLocation::urlFor((int) $row->proposal_id, $row->id))->toBe($narrow->url());
});
