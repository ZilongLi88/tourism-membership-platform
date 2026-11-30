import { useLayoutEffect, useRef } from 'react';
import { adminInput } from '@/components/admin/mutation-panel';

export function BookingDobInput({
    value,
    error,
    onChange,
}: {
    value: string;
    error: string;
    onChange: (value: string) => void;
}) {
    const input = useRef<HTMLInputElement>(null);
    const cursor = useRef<number | null>(null);
    useLayoutEffect(() => {
        if (
            cursor.current !== null &&
            input.current === document.activeElement
        ) {
            input.current?.setSelectionRange(cursor.current, cursor.current);
        }
        cursor.current = null;
    }, [value]);
    function edit(next: string, position: number) {
        cursor.current = position;
        onChange(next);
    }
    return (
        <div>
            <label className="block" htmlFor="booking-search-dob">
                出生日期（年/月/日）
            </label>
            <input
                id="booking-search-dob"
                ref={input}
                type="text"
                className={adminInput}
                placeholder="1950/06/15"
                value={value}
                onChange={(event) => {
                    const raw = event.target.value;
                    const position = event.target.selectionStart ?? raw.length;
                    // Only add boundaries while extending an unambiguous prefix.
                    // Never regroup an edited year/month/day or discard extra digits.
                    let next = raw;
                    if (position === raw.length && raw.startsWith(value)) {
                        if (/^\d{0,4}$/.test(value) && /^\d{5,8}$/.test(raw)) {
                            next =
                                raw.slice(0, 4) +
                                '/' +
                                raw.slice(4, 6) +
                                (raw.length > 6 ? '/' + raw.slice(6) : '');
                        } else if (
                            /^\d{4}\/\d{2}$/.test(value) &&
                            /^\d{4}\/\d{3,4}$/.test(raw)
                        ) {
                            next = raw.slice(0, 7) + '/' + raw.slice(7);
                        }
                    }
                    edit(next, position + next.length - raw.length);
                }}
                onPaste={(event) => {
                    const pasted = event.clipboardData.getData('text');
                    const field = event.currentTarget;
                    // A complete compact date can replace the whole field. A partial
                    // selection is an ordinary edit, never a new inferred date.
                    if (
                        /^\d{8}$/.test(pasted) &&
                        field.selectionStart === 0 &&
                        field.selectionEnd === value.length
                    ) {
                        event.preventDefault();
                        const next =
                            pasted.slice(0, 4) +
                            '/' +
                            pasted.slice(4, 6) +
                            '/' +
                            pasted.slice(6);
                        edit(next, next.length);
                    }
                }}
                onKeyDown={(event) => {
                    const field = event.currentTarget;
                    const start = field.selectionStart;
                    if (
                        start === null ||
                        start !== field.selectionEnd ||
                        event.ctrlKey ||
                        event.metaKey ||
                        event.altKey
                    )
                        return;
                    if (
                        event.key === 'Backspace' &&
                        start > 1 &&
                        value[start - 1] === '/'
                    ) {
                        event.preventDefault();
                        edit(
                            value.slice(0, start - 2) + value.slice(start - 1),
                            start - 2,
                        );
                    } else if (
                        event.key === 'Delete' &&
                        value[start] === '/' &&
                        start + 1 < value.length
                    ) {
                        event.preventDefault();
                        edit(
                            value.slice(0, start + 1) + value.slice(start + 2),
                            start + 1,
                        );
                    }
                }}
                aria-invalid={Boolean(error)}
                aria-describedby={
                    error
                        ? 'booking-search-dob-hint booking-search-dob-error'
                        : 'booking-search-dob-hint'
                }
            />
            <p
                id="booking-search-dob-hint"
                className="text-sm text-muted-foreground"
            >
                可不填；可输入 19600813 或 1960/08/13，分隔符会自动添加。
            </p>
            {error && (
                <p
                    id="booking-search-dob-error"
                    className="text-sm text-destructive"
                    role="alert"
                >
                    {error}
                </p>
            )}
        </div>
    );
}
