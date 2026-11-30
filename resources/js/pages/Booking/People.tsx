import { useState } from 'react';
import { Link, router, useForm } from '@inertiajs/react';
import PublicLayout from '@/layouts/public-layout';
import MemberLayout from '@/layouts/member-layout';
import { Button } from '@/components/ui/button';
import { FormErrors } from '@/components/application/form-feedback';
import type { EntryProps, PeopleInput } from '@/types/booking-entry';
const inputClass =
    'mt-2 block min-h-12 w-full rounded-lg border px-4 py-3 text-lg';
export default function People({
    mode,
    departure,
    booker,
    intent,
    input,
    state,
}: EntryProps & {
    intent: string;
    input: PeopleInput;
    state: 'editing' | 'ready' | 'review';
}) {
    const [previewing, setPreviewing] = useState(false);
    const form = useForm<PeopleInput>(
        mode === 'member'
            ? {
                  booker_travels: input.booker_travels,
                  travelers: input.travelers,
              }
            : input,
    );
    const Layout = mode === 'member' ? MemberLayout : PublicLayout;
    const path =
        mode === 'member'
            ? `/member/booking/${intent}`
            : `/booking/guest/${intent}`;
    const count =
        form.data.travelers.length + (form.data.booker_travels ? 1 : 0);
    return (
        <Layout title="预订人和旅客资料">
            <div className="mx-auto max-w-2xl space-y-6 text-lg">
                <p>第 2 步 · 核对资料</p>
                <h2 className="text-2xl font-semibold">{departure.title}</h2>
                <p>{departure.starts_at.label}</p>
                <p>当前可用名额 {departure.available} · 尚未预留座位</p>
                {!form.isDirty && state === 'review' && (
                    <div role="status" className="rounded-xl border-2 p-5">
                        需要确认这些旅客资料后才能继续。请联系 客服
                        协助核实。这里不会自动关联任何已有账户。
                    </div>
                )}
                {!form.isDirty && state === 'ready' && (
                    <div role="status" className="rounded-xl border-2 p-5">
                        资料检查完成，可以查看价格。确认预订前不会预留座位。
                    </div>
                )}
                {!form.isDirty && state === 'ready' && (
                    <Button
                        className="min-h-12 text-lg"
                        disabled={form.processing || previewing}
                        onClick={() =>
                            router.post(
                                `${path}/preview`,
                                {},
                                {
                                    onStart: () => setPreviewing(true),
                                    onFinish: () => setPreviewing(false),
                                },
                            )
                        }
                    >
                        查看价格
                    </Button>
                )}
                <form
                    className="space-y-6"
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.put(path, { onSuccess: () => form.setDefaults() });
                    }}
                >
                    <fieldset
                        disabled={form.processing}
                        className="space-y-5 rounded-xl border p-5"
                    >
                        <legend className="px-2 text-xl font-semibold">
                            预订人
                        </legend>
                        {booker ? (
                            <>
                                <p>{booker.name}</p>
                                <p>{booker.phone ?? '未填写电话'}</p>
                            </>
                        ) : (
                            <>
                                <label className="block">
                                    预订人姓名
                                    <input
                                        required
                                        maxLength={512}
                                        className={inputClass}
                                        value={form.data.name ?? ''}
                                        onChange={(e) =>
                                            form.setData('name', e.target.value)
                                        }
                                    />
                                </label>
                                <label className="block">
                                    预订人电话（选填）
                                    <input
                                        type="tel"
                                        maxLength={40}
                                        className={inputClass}
                                        value={form.data.phone ?? ''}
                                        onChange={(e) =>
                                            form.setData(
                                                'phone',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </label>
                            </>
                        )}
                        <label className="flex min-h-12 items-center gap-3">
                            <input
                                type="checkbox"
                                className="size-6"
                                checked={form.data.booker_travels}
                                onChange={(e) =>
                                    form.setData(
                                        'booker_travels',
                                        e.target.checked,
                                    )
                                }
                            />
                            预订人也参加行程
                        </label>
                        <p>不参加行程也可以为亲友填写资料。</p>
                    </fieldset>
                    <h2 className="text-xl font-semibold">
                        其他旅客 · 共 {count} 位旅客
                    </h2>
                    {form.data.travelers.map((t, i) => (
                        <fieldset
                            disabled={form.processing}
                            className="space-y-4 rounded-xl border p-5"
                            key={i}
                        >
                            <legend className="px-2 font-semibold">
                                其他旅客 {i + 1}
                            </legend>
                            <label className="block">
                                旅客 {i + 1} 姓名
                                <input
                                    required
                                    maxLength={512}
                                    className={inputClass}
                                    value={t.name}
                                    onChange={(e) =>
                                        form.setData(
                                            'travelers',
                                            form.data.travelers.map((p, j) =>
                                                j === i
                                                    ? {
                                                          ...p,
                                                          name: e.target.value,
                                                      }
                                                    : p,
                                            ),
                                        )
                                    }
                                />
                            </label>
                            <label className="block">
                                旅客 {i + 1} 电话（选填）
                                <input
                                    type="tel"
                                    maxLength={40}
                                    className={inputClass}
                                    value={t.phone}
                                    onChange={(e) =>
                                        form.setData(
                                            'travelers',
                                            form.data.travelers.map((p, j) =>
                                                j === i
                                                    ? {
                                                          ...p,
                                                          phone: e.target.value,
                                                      }
                                                    : p,
                                            ),
                                        )
                                    }
                                />
                            </label>
                            <Button
                                type="button"
                                variant="outline"
                                className="min-h-12"
                                onClick={() =>
                                    form.setData(
                                        'travelers',
                                        form.data.travelers.filter(
                                            (_, j) => i !== j,
                                        ),
                                    )
                                }
                            >
                                移除旅客 {i + 1}
                            </Button>
                        </fieldset>
                    ))}
                    <Button
                        type="button"
                        variant="outline"
                        className="min-h-12 text-lg"
                        disabled={
                            form.processing || form.data.travelers.length >= 9
                        }
                        onClick={() =>
                            form.setData('travelers', [
                                ...form.data.travelers,
                                { name: '', phone: '' },
                            ])
                        }
                    >
                        添加旅客
                    </Button>
                    <p>
                        每位旅客按自己的会员资格核价。预订人的 VIP
                        优惠不会转给其他旅客。新访客
                        按普通资格处理，已有或待核实身份请联系 客服。
                    </p>
                    {count === 0 && (
                        <p>请添加至少一位旅客，或选择预订人参加行程。</p>
                    )}
                    <FormErrors errors={form.errors} />
                    <Button
                        className="min-h-12 text-lg"
                        disabled={
                            form.processing ||
                            count === 0 ||
                            departure.available < count
                        }
                    >
                        {form.processing ? '正在检查…' : '检查并保存资料'}
                    </Button>
                    {departure.available < count && (
                        <p>
                            当前名额不足，请选择其他班次。填写资料不会预留座位。
                        </p>
                    )}
                </form>
                <Link className="block underline" href="/tours">
                    返回行程目录
                </Link>
            </div>
        </Layout>
    );
}
