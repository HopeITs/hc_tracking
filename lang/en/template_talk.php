<?php

/*
| The "Who fills the report" and "Requests and comments" folds of the report
| template page (Report Template Builder, Task 1.6).
*/

return [
    'fillers' => [
        'title' => 'Who fills the report',
        'help' => 'The main person and anyone beside them hear about every change to this template. Only the MEAL Manager changes this list.',
        'main_label' => 'Main person',
        'main_choose' => 'Choose a person',
        'main_none' => 'Nobody chosen yet',
        'other_label' => 'Also fills it',
        'add' => 'Add another person who fills it',
        'remove' => 'Remove this person',
        'save' => 'Save',
        'saved' => 'Who fills the report is saved.',
        'main_tag' => 'Main',
        'main_required' => 'Choose who fills this report first.',
        'main_required_to_confirm' => 'Choose who fills this report first.',
        'unknown_user' => 'Choose people who have an account.',
    ],

    'talk' => [
        'title' => 'Requests and comments',
        'open_count' => '{0} No open requests|{1} One open request|[2,*] :count open requests',
    ],

    'requests' => [
        'heading' => 'Change requests',
        'help' => 'Ask the MEAL Manager to change this template. Say what you need and why.',
        'body_label' => 'What should change',
        'reason_label' => 'Why',
        'send' => 'Send the request',
        'sent' => 'Your request was sent to the MEAL Manager.',
        'empty' => 'No change requests yet.',
        'asked_by' => ':name, :date',
        'reason_prefix' => 'Why',
        'reply_prefix' => 'Reply',
        'reply_label' => 'Reply',
        'reply_placeholder' => 'Write a reply (needed to decline)',
        'mark_done' => 'Mark done',
        'decline' => 'Decline',
        'decided' => 'The request was answered.',
        'stale' => 'This request was already answered. The list is updated.',
    ],

    'comments' => [
        'heading' => 'Comments',
        'help' => 'Leave a note for the MEAL Manager about this template.',
        'body_label' => 'Your comment',
        'send' => 'Add the comment',
        'sent' => 'Your comment was added.',
        'empty' => 'No comments yet.',
    ],
];
