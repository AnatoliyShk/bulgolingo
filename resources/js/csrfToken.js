// The layout carries no csrf-token meta tag, so the token for a fetch() call
// comes from the XSRF-TOKEN cookie Laravel sets on every web response — the
// same one Inertia reads for the rest of the app. It arrives url-encoded.
export function csrfToken() {
    const cookie = document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='))

    return cookie ? decodeURIComponent(cookie.slice('XSRF-TOKEN='.length)) : ''
}
