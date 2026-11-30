import test from 'node:test';
import assert from 'node:assert/strict';
import { activeAdminDestination, adminBreadcrumbs, adminNavigation, customerSectionActive } from '../../resources/js/lib/admin-navigation.ts';

test('all existing global destinations remain available exactly once', () => {
    const destinations = adminNavigation.flatMap(g => g.items.map(i => i.href));
    assert.equal(new Set(destinations).size, destinations.length);
    assert.deepEqual([...destinations].sort(), ['/admin', '/admin/inbox', '/admin/tours', '/admin/departures', '/admin/bookings', '/admin/bookings/create', '/admin/customers', '/admin/activities', '/admin/settings'].sort());
});
test('active destination matches route boundaries and the most specific section', () => {
    for (const [path, expected] of [
        ['/admin?tab=recent', '/admin'], ['/admin/bookings/create/draft', '/admin/bookings/create'],
        ['/admin/bookings/id/financials', '/admin/bookings'], ['/admin/bookings/id/refunds/refund', '/admin/bookings'],
        ['/admin/departures/id/travel', '/admin/departures'], ['/admin/customers/id/suns', '/admin/customers'],
        ['/admin/customers/id/membership/manage', '/admin/customers'], ['/admin/tours/id/departures/create', '/admin/tours'],
        ['/admin/activities/id/customers', '/admin/activities'], ['/admin/settings/', '/admin/settings'],
        ['/admin/bookings-unrelated', undefined],
    ]) assert.equal(activeAdminDestination(path), expected);
});
test('membership management does not activate membership history', () => {
    const base = '/admin/customers/id/membership';
    assert.equal(customerSectionActive(base + '/manage', base), false);
    assert.equal(customerSectionActive(base + '/record', base), true);
    assert.equal(customerSectionActive(base + '?page=2', base), true);
    assert.equal(customerSectionActive(base + '-other', base), false);
});
test('breadcrumbs keep contextual parents without displaying raw identifiers or creating invalid routes', () => {
    const id = '11111111-1111-4111-8111-111111111111';
    assert.deepEqual(adminBreadcrumbs(`/admin/bookings/${id}/financials`, '财务明细'), [
        {label: '管理首页', href: '/admin'}, {label: '预订管理', href: '/admin/bookings'},
        {label: '预订详情', href: `/admin/bookings/${id}`}, {label: '财务明细'},
    ]);
    assert.deepEqual(adminBreadcrumbs('/admin/bookings/create/draft', '创建预订'), [
        {label: '管理首页', href: '/admin'}, {label: '预订管理', href: '/admin/bookings'}, {label: '创建预订'},
    ]);
    assert.deepEqual(adminBreadcrumbs('/admin', '运营管理首页'), [{label: '运营管理首页'}]);
});
