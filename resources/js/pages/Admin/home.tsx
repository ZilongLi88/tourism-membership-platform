import { Link } from '@inertiajs/react';
import {
    ArrowRight,
    CalendarDays,
    ClipboardList,
    Inbox,
    Plus,
    Users,
} from 'lucide-react';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
} from '@/components/ui/card';
import AdminLayout from '@/layouts/admin-layout';

const workspaces = [
    {
        id: 'departures',
        title: '出发班次',
        description: '查看班次安排、座位与行程资料。',
        icon: CalendarDays,
        links: [
            {
                href: '/admin/departures',
                label: '查看出发班次',
                detail: '查看日期、状态与座位信息',
            },
            {
                href: '/admin/tours',
                label: '行程目录',
                detail: '管理行程资料与关联班次',
            },
        ],
    },
    {
        id: 'bookings',
        title: '预订管理',
        description: '查找已有预订，或开始新的客户预订。',
        icon: ClipboardList,
        links: [
            {
                href: '/admin/bookings',
                label: '查找预订',
                detail: '查看旅客、预订状态与财务明细',
            },
            {
                href: '/admin/bookings/create',
                label: '创建预订',
                detail: '核对客户、选择班次并确认价格',
            },
        ],
    },
    {
        id: 'customers',
        title: '客户资料',
        description: '查阅客户历史、会员资格与 VIP 活动。',
        icon: Users,
        links: [
            {
                href: '/admin/customers',
                label: '客户资料与历史',
                detail: '从客户资料进入会员、小太阳与历史记录',
            },
            {
                href: '/admin/activities',
                label: 'VIP 活动管理',
                detail: '查看活动安排与报名记录',
            },
        ],
    },
    {
        id: 'inbox',
        title: '运营待核查',
        description: '按类别查看核查证据，前往相关业务页面。',
        icon: Inbox,
        links: [
            {
                href: '/admin/inbox',
                label: '打开运营待核查',
                detail: '查看出行结算、退款等类别的核查记录',
            },
        ],
        note: '部分记录需先指定客户或预订；查看记录不代表已完成处理。',
    },
];

export default function AdminHome() {
    return (
        <AdminLayout title="运营管理首页">
            <section
                aria-labelledby="dashboard-welcome"
                className="flex flex-col gap-5 rounded-xl border border-teal-900/10 bg-teal-50/60 p-5 sm:p-6 lg:flex-row lg:items-center lg:justify-between"
            >
                <div className="max-w-xl space-y-2">
                    <p className="text-xs font-semibold tracking-wider text-teal-800">
                        日常运营工作台
                    </p>
                    <h2
                        id="dashboard-welcome"
                        className="text-xl font-semibold text-slate-900 sm:text-2xl"
                    >
                        从这里开始今天的工作
                    </h2>
                    <p className="text-sm leading-6 text-slate-600">
                        安排出发班次、处理预订、查阅客户资料，快速进入需要的工作页面。
                    </p>
                </div>
                <Button
                    asChild
                    className="min-h-11 shrink-0 self-start px-5 lg:self-auto"
                >
                    <Link href="/admin/bookings/create">
                        <Plus aria-hidden="true" />
                        创建预订
                    </Link>
                </Button>
            </section>
            <section
                aria-labelledby="dashboard-shortcuts"
                className="space-y-4"
            >
                <h2
                    id="dashboard-shortcuts"
                    className="text-base font-semibold text-slate-900"
                >
                    常用工作入口
                </h2>
                <div className="grid gap-4 md:grid-cols-2 xl:gap-6">
                    {workspaces.map(
                        ({
                            id,
                            title,
                            description,
                            icon: Icon,
                            links,
                            note,
                        }) => (
                            <Card
                                key={id}
                                role="region"
                                aria-labelledby={`dashboard-${id}`}
                                className="gap-4 border-stone-200 bg-white shadow-none"
                            >
                                <CardHeader>
                                    <div className="mb-2 flex items-center gap-3">
                                        <span className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-stone-100 text-teal-900">
                                            <Icon
                                                aria-hidden="true"
                                                className="size-5"
                                            />
                                        </span>
                                        <h3
                                            id={`dashboard-${id}`}
                                            className="text-lg font-semibold"
                                        >
                                            {title}
                                        </h3>
                                    </div>
                                    <CardDescription className="leading-6">
                                        {description}
                                    </CardDescription>
                                </CardHeader>
                                <CardContent className="space-y-3">
                                    <ul className="divide-y divide-stone-100">
                                        {links.map(
                                            ({ href, label, detail }) => (
                                                <li key={href}>
                                                    <Link
                                                        href={href}
                                                        className="group flex min-h-11 items-center justify-between gap-3 rounded-lg px-2 py-3 transition-colors hover:bg-teal-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-700"
                                                    >
                                                        <span className="min-w-0">
                                                            <span className="block text-sm font-semibold text-teal-900">
                                                                {label}
                                                            </span>
                                                            <span className="mt-1 block text-sm leading-5 text-slate-500">
                                                                {detail}
                                                            </span>
                                                        </span>
                                                        <ArrowRight
                                                            aria-hidden="true"
                                                            className="size-4 shrink-0 text-slate-400 group-hover:text-teal-800"
                                                        />
                                                    </Link>
                                                </li>
                                            ),
                                        )}
                                    </ul>
                                    {note && (
                                        <p className="rounded-lg bg-stone-50 p-3 text-xs leading-5 text-slate-500">
                                            {note}
                                        </p>
                                    )}
                                </CardContent>
                            </Card>
                        ),
                    )}
                </div>
            </section>
        </AdminLayout>
    );
}
