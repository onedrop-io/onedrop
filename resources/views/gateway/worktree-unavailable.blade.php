<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    @if (in_array($reason, ['starting', 'waiting'], true))
        <meta http-equiv="refresh" content="{{ $reason === 'starting' ? 3 : 15 }}">
    @endif
    <title>{{ match ($reason) { 'starting' => 'Starting…', 'waiting' => 'Waiting for a free copy', default => 'Not available here' } }}</title>
    <style>
        :root { color-scheme: light dark; }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; font-family: ui-sans-serif, system-ui, sans-serif; background: Canvas; color: CanvasText; }
        main { max-width: 26rem; padding: 2rem; text-align: center; line-height: 1.5; }
        h1 { font-size: 1.1rem; margin: 0 0 .5rem; }
        p { margin: 0 0 1rem; opacity: .75; font-size: .9rem; }
        ol { list-style: none; margin: 0 auto 1rem; padding: 0; display: inline-block; text-align: left; font-size: .9rem; }
        li { margin: .25rem 0; opacity: .5; }
        li::before { content: '○'; display: inline-block; width: 1.4em; }
        li.done { opacity: .75; }
        li.done::before { content: '✓'; }
        li.current { opacity: 1; font-weight: 600; }
        li.current::before { content: '●'; animation: pulse 1.2s ease-in-out infinite; }
        @keyframes pulse { 50% { opacity: .3; } }
    </style>
</head>
<body>
<main>
    @if ($reason === 'starting')
        <h1>Starting…</h1>
        @if (count($steps ?? []) > 1)
            <p>OneDrop is making this worktree's own copy of the app{{ ($minutes ?? 0) > 0 ? ' ('.$minutes.' min so far)' : '' }}. A large app takes a few minutes.</p>
        @else
            <p>OneDrop is starting this worktree's copy of the app and bringing in its latest changes.</p>
        @endif
        @if (count($steps ?? []) > 0)
            <ol>
                @foreach ($steps as $step)
                    <li class="{{ $step['state'] }}">{{ $step['label'] }}</li>
                @endforeach
            </ol>
        @endif
        <p>This page reloads by itself when it's ready.</p>
    @elseif ($reason === 'waiting')
        <h1>Waiting for a free copy</h1>
        <p>The project already runs as many copies of the app as it may. This worktree gets one as soon as another frees up; this page reloads by itself.</p>
    @elseif ($reason === 'failed')
        <h1>This worktree's copy couldn't be made</h1>
        <p>{{ $error ?: "Its task in OneDrop says why." }}</p>
    @elseif ($reason === 'local-only')
        <h1>Only on its computer</h1>
        <p>This project is kept on its computer only, so its app has no address through OneDrop. Open it on that computer.</p>
    @else
        <h1>No worktree here</h1>
        <p>This worktree was removed, or the address is wrong.</p>
    @endif
</main>
</body>
</html>
