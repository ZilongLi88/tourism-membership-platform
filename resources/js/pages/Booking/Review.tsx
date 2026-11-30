import { Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import PublicLayout from '@/layouts/public-layout';
import MemberLayout from '@/layouts/member-layout';
import { Button } from '@/components/ui/button';
import { FormErrors } from '@/components/application/form-feedback';
import type { EntryProps } from '@/types/booking-entry';

type Price = {
    name: string;
    membership: 'Normal' | 'VIP';
    tour_fee: string;
    vip_rate: string;
    discount: string;
    net_tour_fee: string;
    ticket: string;
    boat: string;
    final: string;
};
type Props = Pick<EntryProps, 'mode' | 'departure'> & {
    intent: string;
    state: string;
    notice: string | null;
    operation_key: string | null;
    preview: {
        participants: Price[];
        total: string;
        available: number;
        after_booking: number;
        reviewedPricingFingerprint: string;
    } | null;
};
export default function Review({
    mode,
    departure,
    intent,
    state,
    notice,
    operation_key,
    preview,
}: Props) {
    const Layout = mode === 'member' ? MemberLayout : PublicLayout;
    const path =
        mode === 'member'
            ? `/member/booking/${intent}`
            : `/booking/guest/${intent}`;
    const [busy, setBusy] = useState(false);
    const form = useForm({ confirmed: false });
    const refresh = () =>
        router.post(
            `${path}/preview`,
            {},
            { onStart: () => setBusy(true), onFinish: () => setBusy(false) },
        );
    return (
        <Layout title="核对价格并预订">
            <div className="mx-auto max-w-2xl space-y-6 text-lg">
                <h2 className="text-2xl font-semibold">{departure.title}</h2>
                <p>{departure.starts_at.label}</p>
                <p>第 3 步 · 查看每位旅客的价格，再确认预订</p>
                {notice && (
                    <p role="alert" className="rounded-xl border-2 p-5">
                        {notice}
                    </p>
                )}
                {state === 'review' ? (
                    <p>请联系 客服 核实旅客资料后再继续。</p>
                ) : preview ? (
                    <>
                        <p>
                            当前可用名额 {preview.available}
                            。确认成功前不预留座位。
                        </p>
                        {preview.participants.map((p, i) => (
                            <section
                                key={i}
                                className="space-y-3 rounded-xl border p-5"
                            >
                                <h3 className="text-xl font-semibold">
                                    旅客 {i + 1} · {p.name}
                                </h3>
                                <p>
                                    会员状态：
                                    {p.membership === 'VIP' ? 'VIP' : '普通'}
                                </p>
                                <dl className="grid grid-cols-2 gap-3">
                                    <dt>团费</dt>
                                    <dd className="text-right">
                                        NZ${p.tour_fee}
                                    </dd>
                                    {p.membership === 'VIP' && (
                                        <>
                                            <dt>
                                                VIP 优惠（
                                                {p.vip_rate.replace(
                                                    /\.?0+$/,
                                                    '',
                                                ) || '0'}
                                                %）
                                            </dt>
                                            <dd className="text-right">
                                                −NZ${p.discount}
                                            </dd>
                                            <dt>优惠后团费</dt>
                                            <dd className="text-right">
                                                NZ${p.net_tour_fee}
                                            </dd>
                                        </>
                                    )}
                                    <dt>门票</dt>
                                    <dd className="text-right">
                                        NZ${p.ticket}
                                    </dd>
                                    <dt>船票</dt>
                                    <dd className="text-right">NZ${p.boat}</dd>
                                    <dt className="font-semibold">小计</dt>
                                    <dd className="text-right font-semibold">
                                        NZ${p.final}
                                    </dd>
                                </dl>
                            </section>
                        ))}
                        <p>
                            VIP
                            优惠仅用于该旅客自己的团费，门票和船票不参与优惠。
                        </p>
                        <p className="text-2xl font-semibold">
                            预订总额：NZ${preview.total}
                        </p>
                        <p>
                            共 {preview.participants.length}{' '}
                            位旅客；按当前名额，预订成功后剩余{' '}
                            {preview.after_booking} 位。
                        </p>
                        <form
                            className="space-y-5"
                            onSubmit={(e) => {
                                e.preventDefault();
                                form.transform((data) => ({
                                    ...data,
                                    operation_key,
                                    reviewedPricingFingerprint:
                                        preview.reviewedPricingFingerprint,
                                }));
                                form.post(`${path}/confirm`, {
                                    onFinish: () =>
                                        form.setData('confirmed', false),
                                });
                            }}
                        >
                            <label className="flex min-h-12 items-start gap-3">
                                <input
                                    className="mt-1 size-6 shrink-0"
                                    type="checkbox"
                                    checked={form.data.confirmed}
                                    disabled={form.processing}
                                    onChange={(e) =>
                                        form.setData(
                                            'confirmed',
                                            e.target.checked,
                                        )
                                    }
                                />
                                我已核对旅客、日期和总额，确认提交预订。提交不会自动付款。
                            </label>
                            <FormErrors errors={form.errors} />
                            <Button
                                className="min-h-12 text-lg"
                                disabled={
                                    !form.data.confirmed || form.processing
                                }
                            >
                                {form.processing ? '正在提交…' : '确认预订'}
                            </Button>
                        </form>
                    </>
                ) : (
                    <>
                        <p>请查看最新价格，核对后再确认。此时尚未预留座位。</p>
                        <Button
                            className="min-h-12 text-lg"
                            disabled={busy || state !== 'ready'}
                            onClick={refresh}
                        >
                            {busy ? '正在查看…' : '重新查看价格'}
                        </Button>
                    </>
                )}
                <Link className="block min-h-12 underline" href={path}>
                    返回旅客资料
                </Link>
                <Link className="block min-h-12 underline" href="/tours">
                    返回行程目录
                </Link>
            </div>
        </Layout>
    );
}
