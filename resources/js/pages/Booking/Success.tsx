import { Link } from '@inertiajs/react';
import { useEffect, useRef } from 'react';
import PublicLayout from '@/layouts/public-layout';
import MemberLayout from '@/layouts/member-layout';
import { bookingStatus } from '@/lib/booking-status';

type Receipt = {
    reference: string;
    status: string;
    departure_status: string;
    tour: string;
    starts_at: { iso: string; label: string };
    ends_at: { iso: string; label: string };
    booker: string;
    booker_travels: boolean;
    travelers: number;
    people: { name: string; status: string; amount: string }[];
    reserved: number;
    total: string;
    payment: 'Unpaid' | 'Recorded';
    cash: { received: string; actual_refunded: string };
    trip_url: string | null;
};
const action =
    'inline-flex min-h-12 items-center justify-center rounded-lg border-2 px-5 py-3 text-lg font-semibold focus-visible:outline-2 focus-visible:outline-offset-4';
export default function Success({
    mode,
    result: r,
}: {
    mode: 'member' | 'guest';
    result: Receipt;
}) {
    const Layout = mode === 'member' ? MemberLayout : PublicLayout;
    const heading = useRef<HTMLHeadingElement>(null);
    useEffect(() => {
        heading.current?.focus();
    }, []);
    return (
        <Layout title="预订结果">
            <div className="mx-auto max-w-2xl space-y-7 text-lg leading-relaxed">
                <section
                    role="status"
                    className="space-y-3 rounded-xl border-2 border-teal-800 bg-teal-50 p-5 text-slate-950"
                >
                    <h2
                        ref={heading}
                        tabIndex={-1}
                        className="text-2xl font-semibold focus:outline-none"
                    >
                        {r.status === 'Cancelled' ? '预订已取消' : '报名已提交'}
                    </h2>
                    <p>
                        预订已收到。当前预订状态：
                        {bookingStatus[r.status] ?? '状态待更新'}。
                    </p>
                    {r.status !== 'Cancelled' &&
                        r.departure_status !== 'Cancelled' &&
                        r.reserved > 0 && (
                            <p>
                                座位已保留，共 {r.reserved} 位。
                                {r.status === 'Pending' &&
                                    '请等待 客服 确认。'}
                            </p>
                        )}
                    {r.departure_status === 'Cancelled' && (
                        <p>
                            此班次已取消，请联系 客服
                            了解后续安排。取消不代表已退款。
                        </p>
                    )}
                    <p className="text-base break-all">
                        预订查询编号：{r.reference}
                    </p>
                </section>
                <section className="space-y-3" aria-labelledby="trip-heading">
                    <h2 id="trip-heading" className="text-2xl font-semibold">
                        {r.tour}
                    </h2>
                    <p>
                        出发：
                        <time dateTime={r.starts_at.iso}>
                            {r.starts_at.label}
                        </time>
                    </p>
                    <p>
                        结束：
                        <time dateTime={r.ends_at.iso}>{r.ends_at.label}</time>
                    </p>
                    <p>
                        预订人：{r.booker}（
                        {r.booker_travels
                            ? '同时参加行程'
                            : '不参加行程，为同行人预订'}
                        ）
                    </p>
                </section>
                <section
                    aria-labelledby="travelers-heading"
                    className="space-y-3"
                >
                    <h2
                        id="travelers-heading"
                        className="text-xl font-semibold"
                    >
                        出行旅客 · {r.travelers} 位
                    </h2>
                    <ul className="space-y-3">
                        {r.people.map((p, i) => (
                            <li key={i} className="rounded-xl border p-4">
                                <p className="font-semibold break-words">
                                    {i + 1}. {p.name}
                                </p>
                                <p>
                                    出行状态：
                                    {bookingStatus[p.status] ?? '状态待更新'}
                                </p>
                                <p>报名时金额：NZ${p.amount}</p>
                            </li>
                        ))}
                    </ul>
                </section>
                <section
                    className="space-y-3 rounded-xl border p-5"
                    aria-labelledby="payment-heading"
                >
                    <h2 id="payment-heading" className="text-xl font-semibold">
                        金额与付款
                    </h2>
                    <p className="text-2xl font-semibold">
                        报名时总额：NZ${r.total}
                    </p>
                    <p>
                        {r.payment === 'Unpaid'
                            ? '当前付款状态：未付款（尚无收款记录）。'
                            : '已有收款记录，请联系 客服 核对付款情况。'}
                    </p>
                    <p>已收款（NZD）：{r.cash.received}</p>
                    <p>已记录退款（NZD）：{r.cash.actual_refunded}</p>
                    <p>
                        提交预订不会自动付款。请联系 客服 了解线下付款安排。
                    </p>
                    <p className="text-base">
                        金额为报名时保存的记录，不代表当前应付余额；取消记录不代表退款完成。
                    </p>
                </section>
                {mode === 'member' ? (
                    <nav
                        aria-label="预订后的下一步"
                        className="flex flex-col gap-3"
                    >
                        <h2 className="text-xl font-semibold">接下来</h2>
                        <Link
                            className={`${action} bg-teal-900 text-white`}
                            href="/member/trips"
                        >
                            查看我的旅程
                        </Link>
                        {r.trip_url && (
                            <Link className={action} href={r.trip_url}>
                                查看此预订详情
                            </Link>
                        )}
                        <Link className={action} href="/member/notifications">
                            查看站内通知
                        </Link>
                    </nav>
                ) : (
                    <section className="space-y-4" aria-labelledby="guest-next">
                        <h2 id="guest-next" className="text-xl font-semibold">
                            请保留此页与查询编号
                        </h2>
                        <p>
                            您可以在当前浏览器会话中刷新查看这份回执，不会重复预订。会话结束后，请联系
                            客服 查询，不必再次报名。
                        </p>
                        <h3 className="text-xl font-semibold">
                            想注册会员账号？
                        </h3>
                        <p>
                            注册账号后，可以在会员中心查看后续行程和会员权益。
                        </p>
                        <p>
                            请先联系 客服
                            核实这次预订的身份资料，再按工作人员提供的注册流程办理，以保留原有行程记录。回执本身不能用于认领账号。
                        </p>
                    </section>
                )}
                <Link className={action} href="/tours">
                    继续查看行程
                </Link>
            </div>
        </Layout>
    );
}
