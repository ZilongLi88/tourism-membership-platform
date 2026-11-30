import { useState, type ReactNode } from 'react';
import { usePage } from '@inertiajs/react';
import { Language, type Locale } from './language';
export function MemberLanguage({ children }: { children: ReactNode }) {
    const page = usePage();
    const [locale, update] = useState<Locale>(() => {
        let saved: string | null = null;
        try {
            saved =
                typeof window !== 'undefined'
                    ? localStorage.getItem('member-locale')
                    : null;
        } catch {
            /* Use the page locale or Chinese fallback. */
        }
        const selected =
            page.props.locale ??
            (typeof window !== 'undefined'
                ? (new URLSearchParams(window.location.search).get('locale') ??
                  saved)
                : null);
        return selected === 'en' ? 'en' : 'zh';
    });
    function setLocale(value: Locale) {
        update(value);
        try {
            localStorage.setItem('member-locale', value);
        } catch {
            /* Selection still works when browser storage is unavailable. */
        }
    }
    return (
        <Language.Provider value={{ locale, setLocale }}>
            {children}
        </Language.Provider>
    );
}
