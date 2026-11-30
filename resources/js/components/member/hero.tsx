import { useState } from 'react';
import { Link } from '@inertiajs/react';
import { useMemberLanguage } from './language';
export function MemberHero() {
    const { t } = useMemberLanguage();
    const [failed, setFailed] = useState(false);
    return (
        <section
            aria-label={t('欢迎回来', 'Welcome back')}
            className="relative isolate flex min-h-[280px] items-center overflow-hidden rounded-2xl bg-[#173F3B] p-6 text-white sm:min-h-[300px] sm:p-8"
        >
            {!failed && (
                <img
                    src="/images/member/quiet-lake-1600.svg"
                    srcSet="/images/member/quiet-lake-800.svg 800w, /images/member/quiet-lake-1600.svg 1600w"
                    sizes="(max-width: 800px) 100vw, 1200px"
                    width={1600}
                    height={1066}
                    alt=""
                    fetchPriority="high"
                    decoding="async"
                    onError={() => setFailed(true)}
                    className="absolute inset-0 -z-20 h-full w-full object-cover object-[center_65%]"
                />
            )}
            <div
                aria-hidden="true"
                className="absolute inset-0 -z-10 bg-linear-to-r from-black/75 via-black/55 to-black/25"
            />
            <div className="max-w-2xl space-y-4">
                <h2 className="text-2xl leading-snug font-semibold sm:text-3xl">
                    {t(
                        '欢迎回来，期待下一次出发。',
                        'Welcome back. Your next journey awaits.',
                    )}
                </h2>
                <p className="text-base leading-7 text-white">
                    {t(
                        '在这里查看会员资格、旅行奖励与您的行程。',
                        'Your membership, travel rewards and upcoming journeys, all in one place.',
                    )}
                </p>
                <Link
                    href="/tours"
                    className="inline-flex min-h-12 items-center justify-center rounded-xl bg-white px-5 py-3 text-base font-semibold text-[#115E55] hover:bg-teal-50"
                >
                    {t('探索旅程', 'Explore Tours')}
                </Link>
            </div>
        </section>
    );
}
