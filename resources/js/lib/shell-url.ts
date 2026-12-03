/**
 * The Shell's address with more docker/sandbox/shell-entry arguments: start in a folder (`cd`; FILE-005),
 * in a tmux session (`session`; LAYOUT-005). Through the gateway, the shell's own address is in its `path`.
 */
export function shellUrlWith(
    shellUrl: string,
    viaGateway: boolean,
    args: string[],
): string {
    const url = new URL(shellUrl, window.location.origin);
    const append = (params: URLSearchParams) =>
        args.forEach((arg) => params.append('arg', arg));

    if (viaGateway) {
        const path = new URL(
            url.searchParams.get('path') ?? '/',
            'http://shell',
        );
        append(path.searchParams);
        url.searchParams.set('path', `${path.pathname}${path.search}`);
    } else {
        append(url.searchParams);
    }

    return url.href;
}
