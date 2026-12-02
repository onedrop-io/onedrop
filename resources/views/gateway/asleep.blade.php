<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>The sandbox is asleep</title>
    <style>
        :root { color-scheme: light dark; }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; font-family: ui-sans-serif, system-ui, sans-serif; background: Canvas; color: CanvasText; cursor: pointer; }
        main { max-width: 26rem; padding: 2rem; text-align: center; line-height: 1.5; }
        h1 { font-size: 1.1rem; margin: 0 0 .5rem; }
        p { margin: 0; opacity: .75; font-size: .9rem; }
    </style>
    <script>
        // Shown in the workspace's preview or Shell frame while its sandbox sleeps (SBX-007): the workspace reloads
        // the frame once it wakes the sandbox, and input here counts like input on the workspace itself.
        if (window.parent !== window) {
            window.parent.postMessage({ onedrop: 'asleep' }, '*');
            ['pointerdown', 'keydown'].forEach(function (name) {
                window.addEventListener(name, function () {
                    window.parent.postMessage({ onedrop: 'activity' }, '*');
                });
            });
        }
    </script>
</head>
<body>
<main>
    <h1>The sandbox is asleep</h1>
    <p>It wakes in about a second when you use the workspace. Click here to wake it.</p>
</main>
</body>
</html>
