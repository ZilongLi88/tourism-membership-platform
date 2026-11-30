import { useForm } from '@inertiajs/react';
import { CatalogShell } from '@/components/admin/catalog';
import { MutationPanel, adminInput } from '@/components/admin/mutation-panel';
import type { Tour, Departure } from '@/types/admin-catalog';
export default function Form({
    action,
    tour,
    departure,
    operation_key,
}: {
    action: string;
    tour: Tour | null;
    departure: Departure | null;
    operation_key: string;
}) {
    const isTour = action.startsWith('tour.');
    const creating = action.endsWith('.create');
    const title = isTour
        ? creating
            ? '创建行程'
            : '修改行程目录'
        : creating
          ? '创建草稿班次'
          : '修改班次容量和价格';
    const form = useForm({
        operation_key,
        title: tour?.title ?? '',
        description: tour?.description ?? '',
        starts_at: '',
        ends_at: '',
        capacity: departure?.capacity.total?.toString() ?? '',
        tour_fee_amount: departure?.catalog_prices.tour_fee ?? '',
        ticket_fee_amount: departure?.catalog_prices.ticket_fee ?? '',
        boat_ferry_amount: departure?.catalog_prices.boat_ferry ?? '',
    });
    function send() {
        form.transform((d) =>
            isTour
                ? {
                      operation_key: d.operation_key,
                      title: d.title,
                      description: d.description || null,
                  }
                : {
                      operation_key: d.operation_key,
                      capacity: d.capacity === '' ? null : d.capacity,
                      tour_fee_amount: d.tour_fee_amount || null,
                      ticket_fee_amount: d.ticket_fee_amount || null,
                      boat_ferry_amount: d.boat_ferry_amount || null,
                      ...(creating
                          ? { starts_at: d.starts_at, ends_at: d.ends_at }
                          : {}),
                  },
        );
        if (creating)
            form.post(
                isTour ? '/admin/tours' : `/admin/tours/${tour!.id}/departures`,
            );
        else
            form.patch(
                isTour
                    ? `/admin/tours/${tour!.id}`
                    : `/admin/departures/${departure!.id}`,
            );
    }
    return (
        <CatalogShell title={title}>
            <p>{tour?.title ?? departure?.tour.title}</p>
            <MutationPanel
                title={title}
                description="确认保存本次目录资料。已有旅客价格快照不变。"
                processing={form.processing}
                errors={form.errors}
                onSend={send}
            >
                {isTour ? (
                    <>
                        <label className="block">
                            行程名称
                            <input
                                required
                                maxLength={500}
                                className={adminInput}
                                value={form.data.title}
                                onChange={(e) =>
                                    form.setData('title', e.target.value)
                                }
                            />
                        </label>
                        <label className="block">
                            行程介绍（可选）
                            <textarea
                                maxLength={20000}
                                className={adminInput}
                                value={form.data.description}
                                onChange={(e) =>
                                    form.setData('description', e.target.value)
                                }
                            />
                        </label>
                    </>
                ) : (
                    <>
                        {creating && (
                            <>
                                <p>
                                    日期时间均为奥克兰当地时间。创建后不能在此改期或更换行程。
                                </p>
                                {(['starts_at', 'ends_at'] as const).map(
                                    (key, i) => (
                                        <label className="block" key={key}>
                                            {i === 0
                                                ? '出发时间（奥克兰）'
                                                : '结束时间（奥克兰）'}
                                            <input
                                                required
                                                type="datetime-local"
                                                className={adminInput}
                                                value={form.data[key]}
                                                onChange={(e) =>
                                                    form.setData(
                                                        key,
                                                        e.target.value,
                                                    )
                                                }
                                            />
                                        </label>
                                    ),
                                )}
                            </>
                        )}
                        <label className="block">
                            座位容量
                            <input
                                type="number"
                                min="0"
                                max="2147483647"
                                step="1"
                                className={adminInput}
                                value={form.data.capacity}
                                onChange={(e) =>
                                    form.setData('capacity', e.target.value)
                                }
                            />
                        </label>
                        <p>
                            空白表示未设置，不代表无限座位。发布需要正整数容量，不能低于已预留座位。
                        </p>
                        {(
                            [
                                'tour_fee_amount',
                                'ticket_fee_amount',
                                'boat_ferry_amount',
                            ] as const
                        ).map((key, i) => (
                            <label className="block" key={key}>
                                {
                                    [
                                        '团费（NZD）',
                                        '门票 / 入场费（NZD）',
                                        '船 / 渡轮费（NZD）',
                                    ][i]
                                }
                                <input
                                    type="text"
                                    inputMode="decimal"
                                    className={adminInput}
                                    value={form.data[key]}
                                    onChange={(e) =>
                                        form.setData(key, e.target.value)
                                    }
                                />
                            </label>
                        ))}
                        <p>
                            金额空白表示未提供；0
                            表示明确不收费。这些是商业价格输入，不是旅客最终报价。VIP
                            折扣不在班次中设置。
                        </p>
                    </>
                )}
            </MutationPanel>
        </CatalogShell>
    );
}
