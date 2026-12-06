<?php
$name = htmlspecialchars(getenv('APP_PROJECT_NAME') ?: 'Your app');
// Why the app couldn't be started by itself (app-start.mjs, LOCAL-008); empty when there's no app yet.
$why = trim((string) @file_get_contents('/tmp/onedrop-app-start.why'));
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $name ?></title>
    <style>
        :root { color-scheme: light dark; }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; font-family: ui-sans-serif, system-ui, sans-serif; background: Canvas; color: CanvasText; }
        main { max-width: 28rem; padding: 2rem; text-align: center; }
        h1 { font-size: 1.5rem; margin: 0 0 .5rem; }
        p { margin: 0 0 .75rem; opacity: .65; line-height: 1.5; }
        code { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: .9em; }
        .dot { display: inline-block; width: .5rem; height: .5rem; border-radius: 50%; background: #22c55e; margin-right: .4rem; }
        .dot.wait { background: #f59e0b; }
    </style>
</head>
<body>
<main>
    <h1><?= $name ?></h1>
<?php if ($why !== ''): ?>
    <p data-test="placeholder-why"><span class="dot wait"></span>OneDrop can't tell how to start this app: <?= htmlspecialchars($why) ?>.</p>
    <p>Ask your coding agent to write <code>.onedrop/dev</code>, a script that starts it.</p>
<?php else: ?>
    <p><span class="dot"></span>Sandbox is running. The agent will build your app here.</p>
<?php endif; ?>
</main>
</body>
</html>
