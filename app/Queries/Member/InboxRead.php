<?php

namespace App\Queries\Member;

use App\Data\Member\InboxItem;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

final class InboxRead
{
    private function scoped(string $customer): Builder
    {
        return DB::table('notifications')->where('recipient_customer_id', $customer)->where('payload->channel', 'in_app');
    }

    /** @return array<string, mixed> */
    public function page(string $customer, string $filter, int $size, int $page): array
    {
        $rows = $this->scoped($customer)->when($filter === 'unread', fn (Builder $q) => $q->whereNull('read_at'))
            ->orderByDesc('created_at')->orderByDesc('id')->paginate($size, ['id', 'notification_type', 'created_at', 'read_at'], 'page', $page);

        return ['items' => $rows->getCollection()->map(fn (stdClass $r) => (new InboxItem($r))->toArray())->all(),
            'pagination' => ReadPage::metadata($rows, '/member/notifications', ['filter' => $filter])];
    }

    public function detail(string $customer, string $id): InboxItem
    {
        $row = $this->scoped($customer)->where('id', $id)->first(['id', 'notification_type', 'created_at', 'read_at']);
        abort_if($row === null, 404);

        return new InboxItem($row);
    }
}
