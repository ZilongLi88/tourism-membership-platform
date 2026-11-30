// Existing customer destinations only. Grouping conveys no additional authority.
export const customerNavigationGroups = [
    {
        label: '预订与出行',
        items: [
            { suffix: 'trips', label: '订单' },
            { suffix: 'participants', label: '参团快照' },
            { suffix: 'travel', label: '出行记录' },
            { suffix: 'payments', label: '收款记录' },
            { suffix: 'refunds', label: '退款记录' },
        ],
    },
    {
        label: '会员与小太阳',
        items: [
            { suffix: 'membership', label: '会员历史' },
            { suffix: 'manual-vip', label: '手动 VIP 历史' },
            { suffix: 'suns', label: '小太阳' },
        ],
    },
    {
        label: '推荐关系',
        items: [
            { suffix: 'referrals', label: '推荐关系' },
            { suffix: 'referral-events', label: '推荐奖励记录' },
        ],
    },
    {
        label: '资料核实与审核',
        items: [
            { suffix: 'history/import', label: '核实历史导入' },
            { suffix: 'enrollment', label: '注册身份审核' },
            { suffix: 'recovery', label: '账户恢复审核' },
        ],
    },
];
