import { BookingDobInput } from '@/components/admin/booking-dob-input';
import { bookingDobForSearch } from '@/components/admin/booking-dob';
import { Link, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { CatalogShell, catalogLink } from '@/components/admin/catalog';
import { MutationPanel, adminInput } from '@/components/admin/mutation-panel';
import { operationCard } from '@/components/admin/operations-presentation';
import { FormErrors } from '@/components/application/form-feedback';
import { Button } from '@/components/ui/button';

type Person = {
    selection: string;
    name: string;
    phone: string;
    evidence: string;
    traveler: boolean;
};
type Customer = {
    selection: string;
    name: string;
    phone: string | null;
    date_of_birth: string | null;
    registered: boolean;
    status: string | null;
};
type Departure = {
    selection: string;
    title: string;
    starts_at: { label: string };
    available: number;
    capacity: number;
    reserved: number;
    tour_fee: string | null;
    ticket: string | null;
    boat: string | null;
};
type Preview = {
    booker: { name: string; phone: string | null };
    fingerprint: string;
    total: string;
    departure: Departure;
    capacity: { total: number; reserved: number; after_booking: number };
    participants: {
        name: string;
        membership: string;
        tour_fee: string;
        vip_rate: string;
        discount: string;
        net_tour_fee: string;
        ticket: string;
        boat: string;
        final: string;
    }[];
};
type Input = { departure: string; people: Person[] };
const empty = (): Person => ({
    selection: '',
    name: '',
    phone: '',
    evidence: '',
    traveler: true,
});

export default function Create({
    intent,
    operation_key,
    input,
    preview,
    completed,
}: {
    intent: string;
    operation_key: string;
    input: Input | null;
    preview: Preview | null;
    completed: false | { booking_id: string; status: string; payment: string };
}) {
    const form = useForm({
        intent,
        operation_key,
        departure: input?.departure ?? '',
        people: input?.people ?? [empty()],
    });
    const final = useForm({
        intent,
        operation_key,
        reviewed_pricing_fingerprint: '',
    });
    const [dirty, setDirty] = useState(false);
    const [customers, setCustomers] = useState<Customer[]>([]);
    const [departures, setDepartures] = useState<Departure[]>([]);
    const [page, setPage] = useState({ customers: 1, departures: 1 });
    const [last, setLast] = useState({ customers: 1, departures: 1 });
    const [search, setSearch] = useState({
        name: '',
        phone: '',
        date_of_birth: '',
    });
    const [dobError, setDobError] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [target, setTarget] = useState(0);
    const [labels, setLabels] = useState<Record<string, string>>({});
    async function lookup(kind: 'customers' | 'departures', next = 1) {
        const dob =
            kind === 'customers'
                ? bookingDobForSearch(search.date_of_birth)
                : '';
        if (kind === 'customers') {
            setDobError(
                dob === null
                    ? '请输入完整有效的出生日期（年/月/日），例如 1950/06/15；也可留空。'
                    : '',
            );
            if (dob === null) return;
        }
        setBusy(true);
        setError('');
        try {
            const query = new URLSearchParams({
                intent,
                kind,
                page: String(next),
                ...(kind === 'customers'
                    ? { ...search, date_of_birth: dob ?? '' }
                    : {}),
            });
            const response = await fetch(`/admin/bookings/options?${query}`, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            });
            if (!response.ok) throw new Error();
            const data = await response.json();
            if (kind === 'customers') setCustomers(data.items);
            else setDepartures(data.items);
            setPage((p) => ({ ...p, [kind]: data.page }));
            setLast((p) => ({ ...p, [kind]: data.last_page }));
        } catch {
            setError('无法加载选项，请检查输入或刷新表单。');
        } finally {
            setBusy(false);
        }
    }
    function person(index: number, value: Partial<Person>) {
        setDirty(true);
        form.setData(
            'people',
            form.data.people.map((p, i) =>
                i === index ? { ...p, ...value } : p,
            ),
        );
    }
    function pages(kind: 'customers' | 'departures') {
        return (
            <div className="flex flex-wrap items-center gap-3">
                <Button
                    type="button"
                    variant="outline"
                    disabled={busy || page[kind] <= 1}
                    onClick={() => lookup(kind, page[kind] - 1)}
                >
                    上一页
                </Button>
                <span>
                    第 {page[kind]} / {last[kind]} 页
                </span>
                <Button
                    type="button"
                    variant="outline"
                    disabled={busy || page[kind] >= last[kind]}
                    onClick={() => lookup(kind, page[kind] + 1)}
                >
                    下一页
                </Button>
            </div>
        );
    }
    return (
        <CatalogShell title="创建预订">
            {completed ? (
                <section className="space-y-4 rounded border p-6" role="status">
                    <h2 className="text-xl font-semibold">预订已创建</h2>
                    <p>编号：{completed.booking_id}</p>
                    <p>初始状态：待确认 · 未付款。座位已预留。</p>
                    <Link
                        className={catalogLink}
                        href={`/admin/bookings/${completed.booking_id}`}
                    >
                        查看预订详情
                    </Link>
                    <p>历史价格已保存，不会随目录或会员状态变化。</p>
                    <Link className={catalogLink} href="/admin/bookings/create">
                        创建另一笔预订
                    </Link>
                </section>
            ) : (
                <>
                    <p>
                        先核对客户身份，再选择班次并核算价格。最后确认创建预订；此过程不会收款。
                    </p>
                    <section className={operationCard}>
                        <h2 className="text-xl font-semibold">
                            <span className="mr-2 text-primary">01</span>{' '}
                            客户与旅客
                        </h2>
                        <p>
                            第一位为预订人，可不参团。搜索只用于查找，须人工确认具体身份；搜索无结果不证明没有历史记录。
                        </p>
                        {form.data.people.map((p, index) => (
                            <fieldset
                                key={index}
                                className="min-w-0 space-y-4 rounded-xl border bg-muted/30 p-4 sm:p-5"
                            >
                                <legend className="px-2 font-semibold text-primary">
                                    {index === 0
                                        ? '预订人'
                                        : `人员 ${index + 1}`}
                                </legend>
                                <label className="block space-y-2 text-sm font-medium">
                                    身份来源
                                    <select
                                        className={adminInput}
                                        value={p.selection ? 'existing' : 'new'}
                                        onChange={(e) => {
                                            person(index, empty());
                                            if (e.target.value === 'existing') {
                                                setTarget(index);
                                                lookup('customers');
                                            }
                                        }}
                                    >
                                        <option value="new">
                                            经核查的新 Guest
                                        </option>
                                        <option value="existing">
                                            选择已有客户 / Guest
                                        </option>
                                    </select>
                                </label>
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() => {
                                        setTarget(index);
                                        lookup('customers');
                                    }}
                                >
                                    查找已有客户（人员 {index + 1}）
                                </Button>
                                {p.selection ? (
                                    <p>
                                        已选择：
                                        {labels[p.selection] ??
                                            '此表单已核对的客户'}
                                        。请在下方价格核对中再次确认姓名。
                                    </p>
                                ) : (
                                    <>
                                        <label className="block space-y-2 text-sm font-medium">
                                            Guest 姓名
                                            <input
                                                className={adminInput}
                                                value={p.name}
                                                onChange={(e) =>
                                                    person(index, {
                                                        name: e.target.value,
                                                    })
                                                }
                                            />
                                        </label>
                                        <label className="block space-y-2 text-sm font-medium">
                                            电话（可选）
                                            <input
                                                className={adminInput}
                                                value={p.phone}
                                                onChange={(e) =>
                                                    person(index, {
                                                        phone: e.target.value,
                                                    })
                                                }
                                            />
                                        </label>
                                        <label className="block space-y-2 text-sm font-medium">
                                            已核查的身份依据
                                            <textarea
                                                className={adminInput}
                                                maxLength={2000}
                                                value={p.evidence}
                                                onChange={(e) =>
                                                    person(index, {
                                                        evidence:
                                                            e.target.value,
                                                    })
                                                }
                                            />
                                        </label>
                                    </>
                                )}
                                <FormErrors
                                    errors={Object.fromEntries(
                                        Object.entries(form.errors).filter(
                                            ([key]) =>
                                                key.startsWith(
                                                    `people.${index}.`,
                                                ),
                                        ),
                                    )}
                                />
                                <label className="flex min-h-11 items-center gap-3">
                                    <input
                                        type="checkbox"
                                        checked={p.traveler}
                                        onChange={(e) =>
                                            person(index, {
                                                traveler: e.target.checked,
                                            })
                                        }
                                    />
                                    此人参团（占一个座位）
                                </label>
                                {index > 0 && (
                                    <Button
                                        type="button"
                                        variant="outline"
                                        onClick={() => {
                                            setDirty(true);
                                            form.setData(
                                                'people',
                                                form.data.people.filter(
                                                    (_, i) => i !== index,
                                                ),
                                            );
                                            setTarget(0);
                                        }}
                                    >
                                        移除此创建行
                                    </Button>
                                )}
                            </fieldset>
                        ))}
                        <Button
                            type="button"
                            variant="outline"
                            disabled={form.data.people.length >= 10}
                            onClick={() => {
                                setDirty(true);
                                form.setData('people', [
                                    ...form.data.people,
                                    empty(),
                                ]);
                            }}
                        >
                            添加创建时旅客
                        </Button>
                        <div className="space-y-4 rounded-xl border bg-muted/50 p-4 sm:p-5">
                            <h3 className="font-semibold">
                                为人员 {target + 1} 查找已有客户
                            </h3>
                            {(['name', 'phone'] as const).map((key, i) => (
                                <label
                                    className="block space-y-2 text-sm font-medium"
                                    key={key}
                                >
                                    {['准确姓名', '准确电话'][i]}
                                    <input
                                        className={adminInput}
                                        type="text"
                                        value={search[key]}
                                        onChange={(e) =>
                                            setSearch({
                                                ...search,
                                                [key]: e.target.value,
                                            })
                                        }
                                    />
                                </label>
                            ))}
                            <BookingDobInput
                                value={search.date_of_birth}
                                error={dobError}
                                onChange={(value) => {
                                    setSearch((current) => ({
                                        ...current,
                                        date_of_birth: value,
                                    }));
                                    setDobError('');
                                }}
                            />
                            <Button
                                type="button"
                                disabled={busy}
                                onClick={() => lookup('customers')}
                            >
                                搜索客户
                            </Button>
                            <ul className="space-y-3">
                                {customers.map((c) => (
                                    <li
                                        key={c.selection}
                                        className="rounded border bg-background p-3"
                                    >
                                        <p>
                                            {c.name} · {c.phone ?? '无电话'} ·{' '}
                                            {c.date_of_birth ?? '生日未记录'} ·{' '}
                                            {c.registered ? '已注册' : 'Guest'}{' '}
                                            · {c.status ?? '未记录'}
                                        </p>
                                        <Button
                                            type="button"
                                            variant="outline"
                                            onClick={() => {
                                                person(target, {
                                                    ...empty(),
                                                    selection: c.selection,
                                                });
                                                setLabels({
                                                    ...labels,
                                                    [c.selection]: c.name,
                                                });
                                            }}
                                        >
                                            选定 {c.name}
                                        </Button>
                                    </li>
                                ))}
                            </ul>
                            {!customers.length && <p>暂无查询结果。</p>}
                            {pages('customers')}
                        </div>
                    </section>
                    <section className={operationCard}>
                        <h2 className="text-xl font-semibold">
                            <span className="mr-2 text-primary">02</span>{' '}
                            选择已发布班次
                        </h2>
                        <Button
                            type="button"
                            disabled={busy}
                            onClick={() => lookup('departures')}
                        >
                            加载可预订班次
                        </Button>
                        {departures.map((d) => (
                            <label
                                key={d.selection}
                                className="block cursor-pointer space-y-2 rounded-xl border p-4 has-[:checked]:border-primary has-[:checked]:bg-accent"
                            >
                                <input
                                    type="radio"
                                    name="departure"
                                    checked={
                                        form.data.departure === d.selection
                                    }
                                    onChange={() => {
                                        setDirty(true);
                                        form.setData('departure', d.selection);
                                    }}
                                />{' '}
                                {d.title} · {d.starts_at.label}
                                <p>
                                    容量 {d.capacity} · 已预留 {d.reserved} ·
                                    可用 {d.available}
                                </p>
                                <p>
                                    目录金额 NZD：团费 {d.tour_fee ?? '未设置'}{' '}
                                    / 门票 {d.ticket ?? '未设置'} / 船费{' '}
                                    {d.boat ?? '未设置'}
                                </p>
                            </label>
                        ))}
                        {!departures.length && <p>暂无已加载班次。</p>}
                        {pages('departures')}
                    </section>
                    {error && (
                        <p
                            className="rounded-lg border border-destructive bg-destructive/5 p-4 text-destructive"
                            role="alert"
                        >
                            {error}
                        </p>
                    )}
                    {busy && <p role="status">正在加载…</p>}
                    <FormErrors errors={form.errors} />
                    <FormErrors errors={final.errors} />
                    <Button
                        className="min-h-11 w-full sm:w-auto"
                        type="button"
                        disabled={form.processing || busy}
                        onClick={() =>
                            form.post('/admin/bookings/preview', {
                                onSuccess: () => {
                                    setDirty(false);
                                    final.clearErrors();
                                },
                            })
                        }
                    >
                        {form.processing ? '正在核算…' : '核算并核对价格'}
                    </Button>
                    {preview && !dirty ? (
                        <section className={operationCard}>
                            <h2 className="text-xl font-semibold">
                                <span className="mr-2 text-primary">03</span>{' '}
                                系统价格核对 · NZD
                            </h2>
                            <p>
                                预订人：{preview.booker.name} ·{' '}
                                {preview.booker.phone ?? '无电话'}
                            </p>
                            <p>
                                {preview.departure.title} ·{' '}
                                {preview.departure.starts_at.label}
                            </p>
                            {preview.participants.map((p, i) => (
                                <div
                                    key={i}
                                    className="space-y-2 rounded border p-4"
                                >
                                    <h3 className="font-semibold">
                                        {p.name} · {p.membership}
                                    </h3>
                                    <dl className="grid grid-cols-2 gap-4 lg:grid-cols-3">
                                        {[
                                            ['团费', p.tour_fee],
                                            [
                                                'VIP 团费折扣率',
                                                `${p.vip_rate}%`,
                                            ],
                                            ['折扣金额', p.discount],
                                            ['折后团费', p.net_tour_fee],
                                            ['门票', p.ticket],
                                            ['船 / 渡轮', p.boat],
                                            ['旅客总价', p.final],
                                        ].map(([label, value]) => (
                                            <div key={label}>
                                                <dt className="text-sm text-muted-foreground">
                                                    {label}
                                                </dt>
                                                <dd className="font-semibold">
                                                    {value}
                                                </dd>
                                            </div>
                                        ))}
                                    </dl>
                                </div>
                            ))}
                            <p className="rounded-lg bg-accent p-4 text-xl font-semibold text-primary">
                                预订总价 NZD {preview.total}
                            </p>
                            <p>
                                本次 {preview.participants.length}{' '}
                                人；创建后预计剩余{' '}
                                {preview.capacity.after_booking}{' '}
                                个座位。提交时再次检查价格及座位。
                            </p>
                            <MutationPanel
                                title="创建预订"
                                description="确认身份、旅客、班次和价格。创建后立即预留座位，不会收款。"
                                processing={final.processing}
                                errors={final.errors}
                                onSend={() => {
                                    final.transform((d) => ({
                                        ...d,
                                        reviewed_pricing_fingerprint:
                                            preview.fingerprint,
                                    }));
                                    final.post('/admin/bookings');
                                }}
                            />
                        </section>
                    ) : (
                        <p role="status">请重新核算并核对当前价格后再提交。</p>
                    )}
                </>
            )}
        </CatalogShell>
    );
}
