const KEY = 'rb-mobile-app';

export function markMobileApp(on) {
    try {
        if (on) {
            sessionStorage.setItem(KEY, '1');
        } else {
            sessionStorage.removeItem(KEY);
        }
    } catch {
        /* ignore */
    }
}

export function isMobileApp() {
    try {
        return sessionStorage.getItem(KEY) === '1';
    } catch {
        return false;
    }
}

export function rememberMobileFromRoute(to) {
    if (to?.meta?.mobile) {
        markMobileApp(true);
        return;
    }
    const redirect = to?.query?.redirect;
    if (typeof redirect === 'string' && (redirect === '/mobile' || redirect.startsWith('/mobile?'))) {
        markMobileApp(true);
        return;
    }
    if (['login', 'register', 'verify'].includes(to?.name) || to?.meta?.bare) {
        return;
    }
    markMobileApp(false);
}
