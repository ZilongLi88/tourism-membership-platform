import { Link } from '@inertiajs/react';
import {
    CalendarDays,
    ClipboardList,
    House,
    Inbox,
    Map,
    Plus,
    Settings,
    Sparkles,
    Users,
} from 'lucide-react';
import {
    activeAdminDestination,
    adminNavigation,
} from '@/lib/admin-navigation';
import { cn } from '@/lib/utils';

const icons = {
    home: House,
    inbox: Inbox,
    map: Map,
    calendar: CalendarDays,
    bookings: ClipboardList,
    plus: Plus,
    users: Users,
    activity: Sparkles,
    settings: Settings,
};

export function AdminNavigation({
    url,
    onNavigate,
}: {
    url: string;
    onNavigate?: () => void;
}) {
    const active = activeAdminDestination(url);
    return (
        <nav aria-label="管理导航" className="space-y-6 px-3 py-5">
            {adminNavigation.map((group) => (
                <div key={group.label}>
                    <p className="mb-2 px-3 text-xs font-semibold tracking-wider text-slate-500">
                        {group.label}
                    </p>
                    <ul className="space-y-1">
                        {group.items.map((item) => {
                            const Icon = icons[item.icon];
                            return (
                                <li key={item.href}>
                                    <Link
                                        href={item.href}
                                        onClick={onNavigate}
                                        aria-current={
                                            active === item.href
                                                ? 'page'
                                                : undefined
                                        }
                                        className={cn(
                                            'flex min-h-11 items-center gap-3 rounded-lg px-3 py-2 text-sm font-medium transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-700',
                                            active === item.href
                                                ? 'bg-teal-50 text-teal-900 ring-1 ring-teal-700/15'
                                                : 'text-slate-600 hover:bg-stone-100 hover:text-slate-950',
                                        )}
                                    >
                                        <Icon
                                            aria-hidden="true"
                                            className="size-[18px] shrink-0"
                                        />
                                        {item.label}
                                    </Link>
                                </li>
                            );
                        })}
                    </ul>
                </div>
            ))}
        </nav>
    );
}
