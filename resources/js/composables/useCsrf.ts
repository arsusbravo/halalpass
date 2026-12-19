export function getCsrfToken(): string {
    return decodeURIComponent(
        document.cookie
            .split('; ')
            .find(r => r.startsWith('XSRF-TOKEN='))
            ?.split('=')[1] ?? '',
    );
}
