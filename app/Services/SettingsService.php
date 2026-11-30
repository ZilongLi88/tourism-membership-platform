<?php

namespace App\Services;

use App\Models\SystemSetting;
use App\Support\Services\ApplicationError;
use App\Support\Services\ExactNumbers;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use App\Support\Services\OperationIds;
use App\Support\Services\PostgresLocks;
use App\Support\Services\PricingSettingInput;
use App\Support\Services\ServiceAccess;
use App\Support\Services\ServiceEvidence;
use App\Support\Services\SourceReference;
use App\Support\Services\SourceType;
use App\Support\Services\Transactions;
use App\Support\Services\TransactionScope;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

final readonly class SettingsService
{
    public function __construct(private ServiceEvidence $evidence, private PostgresLocks $locks, private ServiceAccess $access) {}

    public function effectiveSunValue(CarbonImmutable $at): SystemSetting
    {
        $setting = SystemSetting::on($this->evidence->db->getName())->where('setting_key', 'sun_nzd_value')
            ->where('effective_from', '<=', $at->utc()->format('Y-m-d H:i:s.uP'))->orderByDesc('effective_from')->first();
        if ($setting === null) {
            throw new ApplicationError('missing_effective_sun_value');
        }
        ExactNumbers::sunValue($setting->getAttribute('value'));

        return $setting;
    }

    public function appendSunValueVersion(OperationContext $operation, mixed $value, string $reason): SystemSetting
    {
        $submitted = $value;
        $value = ExactNumbers::sunValue($value);
        if (trim($reason) === '') {
            throw new InvalidArgumentException('A setting change requires a reason.');
        }
        $ids = new OperationIds;
        $input = $this->evidence->input($operation, new JsonObject((object) ['value' => $value, 'reason' => $reason]));

        return (new Transactions($this->evidence->db))->run($operation, function ($scope) use ($value, $submitted, $reason, $ids, $input) {
            $operator = $this->access->admin($scope->connection, $scope->operation->actor);
            $this->locks->sunValue($scope, exclusive: true);
            $replay = $this->evidence->replay($scope, SourceType::SystemSetting, null, 'sun-value.changed', $input);
            if ($replay !== null) {
                return SystemSetting::on($scope->connection->getName())->findOrFail($replay->id);
            }
            PricingSettingInput::sun($submitted);
            $now = $scope->operation->clock->now()->utc()->format('Y-m-d H:i:s.uP');
            $query = $scope->connection->table('system_settings')->where('setting_key', 'sun_nzd_value');
            if ((clone $query)->where('effective_from', '>=', $now)->exists()) {
                throw new ApplicationError('setting_effective_time_conflict');
            }
            $version = (int) ((clone $query)->max('version') ?? 0) + 1;
            if ($version === 1 && $value !== '1.000000') {
                throw new ApplicationError('initial_value_requires_baseline');
            }
            $id = $ids->for('setting');
            $scope->connection->table('system_settings')->insert([
                'id' => $id, 'setting_key' => 'sun_nzd_value', 'version' => $version, 'value_type' => 'decimal',
                'value' => $value, 'effective_from' => $now, 'changed_by' => $operator, 'changed_at' => $now, 'reason' => $reason,
            ]);
            $this->evidence->record($scope, $ids, new SourceReference(SourceType::SystemSetting, $id), 'sun-value.changed', $reason, $input,
                new JsonObject((object) ['id' => $id]));

            return SystemSetting::on($scope->connection->getName())->findOrFail($id);
        });
    }

    public const VIP_KEY = 'vip_tour_fee_discount_percentage';

    public static function vipPercentage(mixed $value): string
    {
        if (! is_string($value) || ! preg_match('/\A\d+(?:\.\d{1,6})?\z/D', $value)) {
            throw new InvalidArgumentException('Exact percentage required.');
        }
        $number = BigDecimal::of($value);
        if ($number->isLessThan(0) || $number->isGreaterThan(100)) {
            throw new InvalidArgumentException('Percentage outside range.');
        }

        return (string) $number->toScale(6);
    }

    public function effectiveVipDiscount(CarbonImmutable $at): SystemSetting
    {
        $setting = SystemSetting::on($this->evidence->db->getName())->where('setting_key', self::VIP_KEY)
            ->where('effective_from', '<=', $at->utc()->format('Y-m-d H:i:s.uP'))->orderByDesc('effective_from')->first();
        if ($setting === null || $setting->getRawOriginal('value_type') !== 'decimal') {
            throw new ApplicationError('missing_effective_vip_discount');
        }
        self::vipPercentage($setting->value);

        return $setting;
    }

    /** Caller is in lock stage 1, before any Customer/Departure locks. */
    public function lockVipDiscount(TransactionScope $scope, bool $exclusive = false): void
    {
        $scope->assertActive();
        $function = $exclusive ? 'pg_advisory_xact_lock' : 'pg_advisory_xact_lock_shared';
        $scope->connection->select("SELECT {$function}(hashtextextended('tourism.schema.setting.vip_tour_fee_discount_percentage', 0))");
    }

    public function appendVipDiscountVersion(OperationContext $operation, mixed $value, string $reason): SystemSetting
    {
        $submitted = $value;
        $value = self::vipPercentage($value);
        if (trim($reason) === '') {
            throw new InvalidArgumentException('Setting reason required.');
        }
        $ids = new OperationIds;
        $input = $this->evidence->input($operation, new JsonObject((object) ['value' => $value, 'reason' => $reason]));

        return (new Transactions($this->evidence->db))->run($operation, function ($scope) use ($value, $submitted, $reason, $ids, $input) {
            $operator = $this->access->admin($scope->connection, $scope->operation->actor);
            $scope->enterLockStage(1);
            $this->lockVipDiscount($scope, true);
            $replay = $this->evidence->replay($scope, SourceType::SystemSetting, null, 'vip-discount.changed', $input);
            if ($replay !== null) {
                return SystemSetting::on($scope->connection->getName())->findOrFail($replay->id);
            }
            PricingSettingInput::vip($submitted);
            $now = $scope->operation->clock->now()->utc()->format('Y-m-d H:i:s.uP');
            $query = $scope->connection->table('system_settings')->where('setting_key', self::VIP_KEY);
            if ((clone $query)->where('effective_from', '>=', $now)->exists()) {
                throw new ApplicationError('setting_effective_time_conflict');
            }
            $id = $ids->for('setting');
            $scope->connection->table('system_settings')->insert(['id' => $id, 'setting_key' => self::VIP_KEY,
                'version' => (int) ((clone $query)->max('version') ?? 0) + 1, 'value_type' => 'decimal', 'value' => $value,
                'effective_from' => $now, 'changed_by' => $operator, 'changed_at' => $now, 'reason' => $reason]);
            $this->evidence->record($scope, $ids, new SourceReference(SourceType::SystemSetting, $id), 'vip-discount.changed', $reason, $input, new JsonObject((object) ['id' => $id]));

            return SystemSetting::on($scope->connection->getName())->findOrFail($id);
        });
    }
}
