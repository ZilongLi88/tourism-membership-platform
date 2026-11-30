import { Link, useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import { ChevronDown, Search } from 'lucide-react';
import { CustomerShell, Pagination } from '@/components/admin/customers';
import { CustomerMembershipBadge } from '@/components/admin/customer-profile';
import { EmptyState } from '@/components/application/states';
import { FieldError, FormErrors } from '@/components/application/form-feedback';
import { SubmitButton } from '@/components/application/submission';
import { Input } from '@/components/ui/input';
import { Button } from '@/components/ui/button';
import type { AdminCustomer } from '@/types/admin-customers';
import type { CatalogPage } from '@/types/catalog';

const advancedKeys = [
    'date_of_birth',
    'customer_id',
    'missing',
    'phone_verification',
    'registration',
    'status',
    'account',
] as const;
const filterOptions = [
    {
        key: 'missing',
        label: '缺失资料',
        options: { dob: '缺失出生日期', phone: '缺失电话' },
    },
    {
        key: 'phone_verification',
        label: '电话验证',
        options: { verified: '已验证', unverified: '未验证' },
    },
    {
        key: 'registration',
        label: '注册状态',
        options: { guest: 'Guest / 未注册', registered: '已注册' },
    },
    {
        key: 'status',
        label: '客户状态',
        options: { Active: '活跃（Active）', Inactive: '非活跃（Inactive）' },
    },
    {
        key: 'account',
        label: '账户状态',
        options: { missing: '无账户', enabled: '未停用', disabled: '已停用' },
    },
] as const;
const accountLabel = (c: AdminCustomer) =>
    !c.account.exists ? '无账户' : c.account.disabled ? '已停用' : '未停用';

export default function Index({
    customers,
    filters,
}: {
    customers: CatalogPage<AdminCustomer>;
    filters: Record<string, string>;
}) {
    const form = useForm({
        customer_id: filters.customer_id ?? '',
        missing: filters.missing ?? '',
        phone_verification: filters.phone_verification ?? '',
        name: filters.name ?? '',
        phone: filters.phone ?? '',
        date_of_birth: filters.date_of_birth ?? '',
        registration: filters.registration ?? '',
        status: filters.status ?? '',
        account: filters.account ?? '',
        sort: filters.sort ?? 'name',
    });
    const [advancedOpen, setAdvancedOpen] = useState(
        advancedKeys.some((key) => Boolean(filters[key])),
    );
    const appliedCount = ['name', 'phone', ...advancedKeys].filter((key) =>
        Boolean(filters[key]),
    ).length;
    const advancedCount = advancedKeys.filter((key) =>
        Boolean(form.data[key]),
    ).length;
    function search(event: FormEvent) {
        event.preventDefault();
        form.get('/admin/customers', {
            preserveState: true,
            onError: () => setAdvancedOpen(true),
        });
    }
    function textFilter(
        key: 'name' | 'phone' | 'date_of_birth' | 'customer_id',
        label: string,
    ) {
        return (
            <div className="space-y-2" key={key}>
                <label
                    htmlFor={`customer-filter-${key}`}
                    className="text-sm font-medium text-slate-700"
                >
                    {label}
                </label>
                <Input
                    id={`customer-filter-${key}`}
                    className="min-h-11 bg-white"
                    type={key === 'date_of_birth' ? 'date' : 'text'}
                    value={form.data[key]}
                    onChange={(e) => form.setData(key, e.target.value)}
                    aria-invalid={Boolean(form.errors[key])}
                    aria-describedby={
                        form.errors[key] ? `customer-error-${key}` : undefined
                    }
                />
                <FieldError
                    id={`customer-error-${key}`}
                    message={form.errors[key]}
                />
            </div>
        );
    }
    return (
        <CustomerShell title="客户列表">
            <section
                aria-labelledby="customer-search-title"
                className="space-y-4 rounded-xl border border-stone-200 bg-stone-50/60 p-4 sm:p-5"
            >
                <div className="space-y-1">
                    <h2
                        id="customer-search-title"
                        className="flex items-center gap-2 text-base font-semibold"
                    >
                        <Search
                            aria-hidden="true"
                            className="size-4 text-teal-800"
                        />
                        查找客户
                    </h2>
                    <p className="text-sm text-slate-500">
                        按完整姓名或电话精确查找；可展开更多条件缩小范围。
                    </p>
                </div>
                <form
                    onSubmit={search}
                    aria-busy={form.processing}
                    className="space-y-4"
                >
                    <div className="grid gap-4 sm:grid-cols-2">
                        {textFilter('name', '姓名')}
                        {textFilter('phone', '电话')}
                    </div>
                    <details
                        open={advancedOpen}
                        onToggle={(e) => setAdvancedOpen(e.currentTarget.open)}
                        className="group rounded-lg border border-stone-200 bg-white"
                    >
                        <summary className="flex min-h-11 cursor-pointer list-none items-center justify-between gap-2 rounded-lg px-4 py-3 text-sm font-medium text-slate-700 focus-visible:outline-2 focus-visible:outline-teal-700 [&::-webkit-details-marker]:hidden">
                            更多筛选条件
                            {advancedCount > 0 &&
                                `（已填写 ${advancedCount} 项）`}
                            <ChevronDown
                                aria-hidden="true"
                                className="size-4 group-open:rotate-180"
                            />
                        </summary>
                        <div className="grid gap-4 border-t border-stone-100 p-4 sm:grid-cols-2 xl:grid-cols-3">
                            {textFilter('date_of_birth', '出生日期')}
                            {textFilter('customer_id', '客户编号')}
                            {filterOptions.map(({ key, label, options }) => (
                                <div key={key} className="space-y-2">
                                    <label
                                        htmlFor={`customer-filter-${key}`}
                                        className="text-sm font-medium text-slate-700"
                                    >
                                        {label}
                                    </label>
                                    <select
                                        id={`customer-filter-${key}`}
                                        className="block min-h-11 w-full rounded-md border border-stone-300 bg-white px-3 text-sm focus-visible:outline-2 focus-visible:outline-teal-700"
                                        value={form.data[key]}
                                        onChange={(e) =>
                                            form.setData(key, e.target.value)
                                        }
                                        aria-invalid={Boolean(form.errors[key])}
                                        aria-describedby={
                                            form.errors[key]
                                                ? `customer-error-${key}`
                                                : undefined
                                        }
                                    >
                                        <option value="">全部</option>
                                        {Object.entries(options).map(
                                            ([value, text]) => (
                                                <option
                                                    key={value}
                                                    value={value}
                                                >
                                                    {text}
                                                </option>
                                            ),
                                        )}
                                    </select>
                                    <FieldError
                                        id={`customer-error-${key}`}
                                        message={form.errors[key]}
                                    />
                                </div>
                            ))}
                        </div>
                    </details>
                    <div className="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
                        <div className="space-y-2">
                            <label
                                htmlFor="customer-sort"
                                className="text-sm font-medium text-slate-700"
                            >
                                排序
                            </label>
                            <select
                                id="customer-sort"
                                className="block min-h-11 w-full rounded-md border border-stone-300 bg-white px-3 text-sm focus-visible:outline-2 focus-visible:outline-teal-700"
                                value={form.data.sort}
                                onChange={(e) =>
                                    form.setData('sort', e.target.value)
                                }
                            >
                                <option value="customer_id">客户编号</option>
                                <option value="name">姓名</option>
                                <option value="registered">注册时间</option>
                            </select>
                        </div>
                        <div className="flex flex-wrap gap-2">
                            <SubmitButton
                                className="min-h-11"
                                processing={form.processing}
                            >
                                搜索客户
                            </SubmitButton>
                            <Button
                                asChild
                                variant="outline"
                                className="min-h-11"
                            >
                                <Link href="/admin/customers">重置</Link>
                            </Button>
                        </div>
                    </div>
                    <FormErrors errors={form.errors} />
                </form>
            </section>
            <section
                aria-labelledby="customer-results-title"
                className="space-y-4"
            >
                <div className="flex flex-wrap items-baseline justify-between gap-2">
                    <h2
                        id="customer-results-title"
                        className="text-lg font-semibold"
                    >
                        客户资料{' '}
                        <span className="ml-2 text-sm font-normal text-slate-500">
                            共 {customers.pagination.total} 位
                        </span>
                    </h2>
                    <p className="text-sm text-slate-500">
                        {appliedCount
                            ? `已应用 ${appliedCount} 项筛选`
                            : '全部客户'}
                    </p>
                </div>
                <p className="text-sm text-muted-foreground">
                    VIP 状态按当前奥克兰业务日期评估；不使用历史状态进行筛选。
                </p>
                {customers.items.length === 0 ? (
                    <EmptyState
                        title="没有符合条件的客户"
                        description="请检查完整姓名、电话及其他精确搜索条件。无结果不代表没有历史记录。"
                        action={
                            <Button
                                asChild
                                variant="outline"
                                className="min-h-11"
                            >
                                <Link href="/admin/customers">
                                    清除筛选，查看客户列表
                                </Link>
                            </Button>
                        }
                    />
                ) : (
                    <>
                        <div className="space-y-3 md:hidden">
                            {customers.items.map((c) => (
                                <article
                                    key={c.id}
                                    className="space-y-3 rounded-xl border border-stone-200 bg-white p-4"
                                >
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <Link
                                            className="inline-flex min-h-11 items-center rounded text-base font-semibold break-words text-teal-900 underline-offset-4 hover:underline focus-visible:outline-2 focus-visible:outline-teal-700"
                                            href={`/admin/customers/${c.id}`}
                                        >
                                            {c.name}
                                        </Link>
                                        <CustomerMembershipBadge customer={c} />
                                    </div>
                                    <dl className="grid grid-cols-2 gap-3 text-sm">
                                        {[
                                            ['电话', c.phone ?? '未记录'],
                                            [
                                                '出生日期',
                                                c.date_of_birth ?? '未记录',
                                            ],
                                            [
                                                '注册',
                                                c.registered_at
                                                    ? '已注册'
                                                    : 'Guest / 未注册',
                                            ],
                                            [
                                                '客户状态',
                                                c.member_status ?? '未记录',
                                            ],
                                            ['账户', accountLabel(c)],
                                        ].map(([label, value]) => (
                                            <div
                                                key={label}
                                                className="min-w-0"
                                            >
                                                <dt className="text-xs text-slate-500">
                                                    {label}
                                                </dt>
                                                <dd className="mt-1 break-words text-slate-700">
                                                    {value}
                                                </dd>
                                            </div>
                                        ))}
                                    </dl>
                                </article>
                            ))}
                        </div>
                        <div
                            className="hidden overflow-x-auto rounded-xl border border-stone-200 md:block"
                            role="region"
                            aria-label="客户搜索结果，可横向滚动"
                            tabIndex={0}
                        >
                            <table className="w-full text-left text-sm">
                                <caption className="sr-only">
                                    客户搜索结果
                                </caption>
                                <thead className="bg-stone-50 text-xs text-slate-500">
                                    <tr>
                                        {[
                                            '姓名',
                                            '电话 / 出生日期',
                                            '注册',
                                            '客户状态',
                                            '会员',
                                            '账户',
                                        ].map((label) => (
                                            <th
                                                scope="col"
                                                className="px-4 py-3 font-medium"
                                                key={label}
                                            >
                                                {label}
                                            </th>
                                        ))}
                                    </tr>
                                </thead>
                                <tbody>
                                    {customers.items.map((c) => (
                                        <tr
                                            key={c.id}
                                            className="border-t border-stone-100 hover:bg-stone-50/70"
                                        >
                                            <td className="px-4 py-3">
                                                <Link
                                                    className="inline-flex min-h-11 items-center rounded font-semibold break-words text-teal-900 underline-offset-4 hover:underline focus-visible:outline-2 focus-visible:outline-teal-700"
                                                    href={`/admin/customers/${c.id}`}
                                                >
                                                    {c.name}
                                                </Link>
                                            </td>
                                            <td className="px-4 py-3">
                                                <p className="whitespace-nowrap text-slate-700">
                                                    {c.phone ?? '电话未记录'}
                                                </p>
                                                <p className="mt-1 text-xs text-slate-500">
                                                    出生日期：
                                                    {c.date_of_birth ??
                                                        '未记录'}
                                                </p>
                                            </td>
                                            <td className="px-4 py-3 text-slate-600">
                                                {c.registered_at
                                                    ? '已注册'
                                                    : 'Guest / 未注册'}
                                            </td>
                                            <td className="px-4 py-3 text-slate-600">
                                                {c.member_status ?? '未记录'}
                                            </td>
                                            <td className="px-4 py-3">
                                                <CustomerMembershipBadge
                                                    customer={c}
                                                />
                                            </td>
                                            <td className="px-4 py-3 text-slate-600">
                                                {accountLabel(c)}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </>
                )}
                <Pagination pagination={customers.pagination} />
            </section>
        </CustomerShell>
    );
}
