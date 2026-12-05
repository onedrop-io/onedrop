//! `onedrop local` against this computer's real Docker and the sandbox image (LOCAL-001..004). Slow (a minute or two),
//! so only with `RUN_DOCKER_TESTS=1 cargo test -p onedrop-local --test docker`.

use onedrop_local::docker;
use onedrop_local::git::testing::{repository, run};
use onedrop_local::proxy::Proxy;
use onedrop_local::stacks::{self, Registry, VolumeKind};
use std::collections::BTreeMap;
use std::time::{Duration, Instant};
use tokio::io::{AsyncReadExt, AsyncWriteExt};

fn enabled() -> bool {
    std::env::var("RUN_DOCKER_TESTS").as_deref() == Ok("1")
}

async fn get(port: u16, host: &str) -> String {
    get_path(port, host, "/").await
}

async fn get_path(port: u16, host: &str, path: &str) -> String {
    let Ok(mut stream) = tokio::net::TcpStream::connect(("127.0.0.1", port)).await else {
        return String::new();
    };
    let request = format!("GET {path} HTTP/1.1\r\nHost: {host}\r\nConnection: close\r\n\r\n");
    let _ = stream.write_all(request.as_bytes()).await;
    let mut answer = String::new();
    let _ = tokio::time::timeout(Duration::from_secs(10), stream.read_to_string(&mut answer)).await;

    answer
}

/// The address's page once the app answers it (Starting… pages until then).
async fn page(port: u16, host: &str) -> String {
    let deadline = Instant::now() + Duration::from_secs(300);

    loop {
        let answer = get(port, host).await;

        if answer.starts_with("HTTP/1.0 200") || answer.starts_with("HTTP/1.1 200") {
            return answer;
        }

        assert!(
            Instant::now() < deadline && !answer.contains("Couldn't start"),
            "{host} never answered: {answer}"
        );
        tokio::time::sleep(Duration::from_secs(1)).await;
    }
}

async fn root(container: &str, script: &str) -> String {
    let output = docker::exec(
        container,
        &["sh".into(), "-c".into(), script.into()],
        &BTreeMap::new(),
        false,
        Some("root"),
        Duration::from_secs(60),
    )
    .await
    .unwrap();

    output.stdout.trim().to_string()
}

/// A command as root in a throwaway container with the volume at /v.
async fn root_in_volume(volume: &str, script: &str) -> String {
    let output = docker::run(
        &[
            "run",
            "--rm",
            "--user",
            "root",
            "--entrypoint",
            "sh",
            "-v",
            &format!("{volume}:/v"),
            docker::DEFAULT_IMAGE,
            "-c",
            script,
        ]
        .map(String::from),
        &BTreeMap::new(),
        Duration::from_secs(60),
    )
    .await
    .unwrap();

    output.stdout.trim().to_string()
}

async fn volumes_folder() -> String {
    let output = docker::run(
        &["info", "--format", "{{.DockerRootDir}}"].map(String::from),
        &BTreeMap::new(),
        Duration::from_secs(30),
    )
    .await
    .unwrap();

    format!("{}/volumes", output.stdout.trim())
}

#[tokio::test(flavor = "multi_thread")]
async fn a_visit_starts_a_worktree_as_a_copy_of_the_main_checkout() {
    if !enabled() {
        return;
    }

    let config = tempfile::tempdir().unwrap();
    std::env::set_var("ONEDROP_CONFIG_DIR", config.path());

    // An app that serves its folder, with an ignored file the copy should get.
    let folder = repository();
    let main = folder.path().join("app");
    std::fs::create_dir_all(main.join(".onedrop")).unwrap();
    std::fs::write(
        main.join(".onedrop/dev"),
        concat!(
            "#!/bin/sh\n",
            // Whether Docker inside answered when the app started (a script that asks too early rebuilds its images).
            "if docker info >/dev/null 2>&1; then echo ready > docker.txt; else echo missing > docker.txt; fi\n",
            "python3 -m http.server 8080 --bind 127.0.0.1 --directory /workspace &\n",
            "exec python3 -m http.server \"$PORT\" --bind 0.0.0.0\n",
        ),
    )
    .unwrap();
    std::fs::set_permissions(
        main.join(".onedrop/dev"),
        std::os::unix::fs::PermissionsExt::from_mode(0o755),
    )
    .unwrap();
    std::fs::write(main.join("index.html"), "main page\n").unwrap();
    // A second server, reached through the sandbox's proxy at /api (as OneDrop's previews are).
    std::fs::write(main.join(".onedrop/routes.json"), r#"{"/api": 8080}"#).unwrap();
    std::fs::create_dir_all(main.join("api")).unwrap();
    std::fs::write(main.join("api/index.html"), "api page\n").unwrap();
    run(&main, &["add", "."]);
    run(&main, &["commit", "-q", "-m", "app"]);
    std::fs::write(main.join(".env"), "SECRET=main\n").unwrap();

    let mut registry = Registry {
        port: docker::free_port().unwrap(),
        ..Registry::default()
    };
    let repository = registry.register(&main);
    registry.save().unwrap();
    let port = registry.port;
    tokio::spawn(Proxy::new().listen(port));

    let all = stacks::stacks(&repository).unwrap();
    let main_stack = all[0].clone();
    let mut cleanup = vec![main_stack.container.clone()];

    let result = async {
        // A visit makes the main checkout's stack.
        let answer = page(port, &format!("{}.localhost", repository.slug)).await;
        assert!(answer.contains("main page"));
        let api = get_path(port, &format!("{}.localhost", repository.slug), "/api/").await;
        assert!(api.contains("api page"), "{api}");
        let docker_ready = get_path(
            port,
            &format!("{}.localhost", repository.slug),
            "/docker.txt",
        )
        .await;
        assert!(docker_ready.contains("ready"), "{docker_ready}");

        // On a btrfs Docker disk (OrbStack, Linux on btrfs) its Docker data is a subvolume, so worktrees snapshot it.
        let kind = stacks::volume_kind(&main_stack.volume(), &registry.image()).await;
        assert_ne!(kind, VolumeKind::Btrfs);

        if kind == VolumeKind::Subvolume {
            // A plain folder (a stack made before) becomes one with its files.
            let plain = "onedrop-local-test-plain-docker";
            let _ = docker::run(
                &["volume", "create", plain].map(String::from),
                &BTreeMap::new(),
                Duration::from_secs(30),
            )
            .await;
            root_in_volume(plain, "echo kept > /v/marker").await;
            let converted = docker::run(
                &stacks::btrfs_args(
                    &volumes_folder().await,
                    &registry.image(),
                    "convert",
                    &[plain],
                ),
                &BTreeMap::new(),
                Duration::from_secs(120),
            )
            .await
            .unwrap();
            assert!(converted.ok(), "{}", converted.stderr);
            assert_eq!(
                stacks::volume_kind(plain, &registry.image()).await,
                VolumeKind::Subvolume
            );
            assert_eq!(root_in_volume(plain, "cat /v/marker").await, "kept");
            let _ = docker::run(
                &["volume", "rm", plain].map(String::from),
                &BTreeMap::new(),
                Duration::from_secs(60),
            )
            .await;
        }

        // Its Docker data, which a worktree's copy should get.
        root(
            &main_stack.container,
            "echo kept > /var/lib/docker/onedrop-marker",
        )
        .await;

        let fix = folder.path().join("fix");
        run(
            &main,
            &["worktree", "add", "-q", fix.to_str().unwrap(), "-b", "fix"],
        );
        std::fs::write(fix.join("index.html"), "fix page\n").unwrap();
        let fix_stack = stacks::stacks(&repository).unwrap()[1].clone();
        cleanup.push(fix_stack.container.clone());

        let answer = page(port, &format!("fix.{}.localhost", repository.slug)).await;
        assert!(answer.contains("fix page"), "{answer}");
        assert_eq!(
            std::fs::read_to_string(fix.join(".env")).unwrap(),
            "SECRET=main\n"
        );
        assert_eq!(
            root(&fix_stack.container, "cat /var/lib/docker/onedrop-marker").await,
            "kept"
        );
        // The main checkout's stack runs again after the copy.
        assert_eq!(
            stacks::state(&main_stack.container)
                .await
                .unwrap()
                .as_deref(),
            Some("running")
        );
        // git works in the worktree's stack.
        assert_eq!(
            root(
                &fix_stack.container,
                "cd /workspace && git branch --show-current"
            )
            .await,
            "fix"
        );

        // A worktree whose `.onedrop/dev` came after its stack started: `up` starts the app instead of the placeholder.
        let late = folder.path().join("late");
        run(
            &main,
            &[
                "worktree",
                "add",
                "-q",
                late.to_str().unwrap(),
                "-b",
                "late",
            ],
        );
        let late_stack = stacks::stacks(&repository).unwrap()[2].clone();
        cleanup.push(late_stack.container.clone());
        let dev = std::fs::read(late.join(".onedrop/dev")).unwrap();
        std::fs::remove_file(late.join(".onedrop/dev")).unwrap();
        stacks::up(&late_stack, &registry, &|_| {}).await.unwrap();
        tokio::time::sleep(Duration::from_secs(3)).await;
        std::fs::write(late.join(".onedrop/dev"), dev).unwrap();
        std::fs::set_permissions(
            late.join(".onedrop/dev"),
            std::os::unix::fs::PermissionsExt::from_mode(0o755),
        )
        .unwrap();
        std::fs::write(late.join("index.html"), "late page\n").unwrap();
        stacks::up(&late_stack, &registry, &|_| {}).await.unwrap();
        let answer = page(port, &format!("late.{}.localhost", repository.slug)).await;
        assert!(answer.contains("late page"), "{answer}");

        // Asleep: a visit wakes it.
        docker::suspend(&fix_stack.container).await.unwrap();
        // Past the time a stack seen running is passed through unasked.
        tokio::time::sleep(Duration::from_secs(11)).await;
        let answer = page(port, &format!("fix.{}.localhost", repository.slug)).await;
        assert!(answer.contains("fix page"));
    }
    .await;

    for container in cleanup {
        let _ = stacks::remove(&container).await;
    }

    result
}
