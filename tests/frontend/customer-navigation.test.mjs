import test from 'node:test';
import assert from 'node:assert/strict';
import { customerNavigationGroups } from '../../resources/js/lib/customer-navigation.ts';
import { customerSectionActive } from '../../resources/js/lib/admin-navigation.ts';

test('grouped customer navigation preserves every historical and review destination', () => {
    const destinations = customerNavigationGroups.flatMap(group => group.items.map(item => item.suffix));
    assert.equal(new Set(destinations).size, destinations.length);
    assert.deepEqual([...destinations].sort(), [
        'trips', 'participants', 'travel', 'payments', 'refunds',
        'membership', 'manual-vip', 'suns', 'referrals', 'referral-events',
        'history/import', 'enrollment', 'recovery',
    ].sort());
});

test('customer history detail paths open one correct group without matching similarly named sections', () => {
    const base = '/admin/customers/customer-id';
    for (const [path, label] of [
        ['trips/record-id', '预订与出行'], ['refunds/record-id', '预订与出行'],
        ['membership/record-id', '会员与小太阳'], ['suns', '会员与小太阳'],
        ['referral-events/record-id', '推荐关系'], ['history/import', '资料核实与审核'],
        ['recovery', '资料核实与审核'],
    ]) {
        const active = customerNavigationGroups.filter(group => group.items.some(item =>
            customerSectionActive(`${base}/${path}?page=2`, `${base}/${item.suffix}`)));
        assert.deepEqual(active.map(group => group.label), [label]);
    }
    assert.equal(customerNavigationGroups.some(group => group.items.some(item =>
        customerSectionActive(`${base}/membership/manage`, `${base}/${item.suffix}`))), false);
});
