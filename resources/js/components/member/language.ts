import { createContext, useContext } from 'react';
export type Locale = 'zh' | 'en';
export const Language = createContext<{
    locale: Locale;
    setLocale: (locale: Locale) => void;
}>({ locale: 'zh', setLocale: () => {} });
export function useMemberLanguage() {
    const { locale, setLocale } = useContext(Language);
    return {
        locale,
        setLocale,
        t: (zh: string, en: string) => (locale === 'en' ? en : zh),
    };
}
