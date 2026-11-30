import { useState, type ReactNode } from 'react';

/** Decorative landscape; all information remains readable if the image fails. */
export function MemberLandscape({
    children,
    compact = false,
}: {
    children: ReactNode;
    compact?: boolean;
}) {
    const [failed, setFailed] = useState(false);
    return (
        <div className="relative isolate flex min-h-44 items-end overflow-hidden bg-[#173F3B] p-6 text-white sm:min-h-48">
            {!failed && (
                <img
                    src="/images/member/mountain-bay-1200.svg"
                    srcSet="/images/member/mountain-bay-600.svg 600w, /images/member/mountain-bay-1200.svg 1200w"
                    sizes={
                        compact
                            ? '(max-width: 767px) 100vw, 600px'
                            : '(max-width: 1200px) 100vw, 1200px'
                    }
                    width={1200}
                    height={764}
                    alt=""
                    loading="lazy"
                    decoding="async"
                    onError={() => setFailed(true)}
                    className="absolute inset-0 -z-20 h-full w-full object-cover object-[center_45%]"
                />
            )}
            <div
                aria-hidden="true"
                className="absolute inset-0 -z-10 bg-linear-to-t from-black/80 via-black/35 to-black/10"
            />
            <div className="space-y-3">{children}</div>
        </div>
    );
}
