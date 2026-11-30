import { Link, useForm } from '@inertiajs/react';
import PublicLayout from '@/layouts/public-layout';
import MemberLayout from '@/layouts/member-layout';
import { Button } from '@/components/ui/button';
import { FormErrors } from '@/components/application/form-feedback';
import type { EntryProps } from '@/types/booking-entry';
export default function Entry({ mode, departure, booker }: EntryProps) {
    const form = useForm({});
    const Layout = mode === 'member' ? MemberLayout : PublicLayout;
    const path =
        mode === 'member'
            ? `/member/departures/${departure.id}/booking`
            : `/booking/departures/${departure.id}`;
    return (
        <Layout title="填写预订资料">
            <div className="mx-auto max-w-2xl space-y-6 text-lg">
                <p>第 1 步 · 选择班次</p>
                <h2 className="text-2xl font-semibold">{departure.title}</h2>
                <p>
                    {departure.starts_at.label} — {departure.ends_at.label}
                </p>
                <p>
                    {departure.available > 0
                        ? `当前可用名额：${departure.available}`
                        : '此班次名额已满，请选择其他班次。'}
                </p>
                <p>
                    填写资料不会预留座位。核对旅客资料后，您可以查看价格，再确认预订。
                </p>
                {booker ? (
                    <p>
                        预订人：{booker.name}。您可以为自己或同行亲友填写资料。
                    </p>
                ) : (
                    <p>
                        无需登录也可填写新访客
                        资料。已有账户可先登录；资料需要核实时，请联系 客服。
                    </p>
                )}
                <FormErrors errors={form.errors} />
                <Button
                    className="min-h-12 text-lg"
                    disabled={form.processing || departure.available < 1}
                    onClick={() => form.post(path)}
                >
                    开始填写
                </Button>
                {mode === 'guest' && (
                    <Link className="block underline" href="/login">
                        已有账户？登录后填写
                    </Link>
                )}
                <Link className="block underline" href="/tours">
                    返回行程目录
                </Link>
            </div>
        </Layout>
    );
}
