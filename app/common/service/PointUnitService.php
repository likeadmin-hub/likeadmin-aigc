<?php

declare(strict_types=1);

namespace app\common\service;

class PointUnitService
{
    public const DEFAULT_UNIT = '算力';
    public const INSUFFICIENT_ACTION_CONFIRM = 'confirm';
    public const INSUFFICIENT_ACTION_REDIRECT = 'redirect';

    public static function unit(): string
    {
        $owner = \app\common\enum\AdminTerminalEnum::isPlatform() ? 'platform' : 'tenant:'.(int)request()->tenantId;
        return \app\common\service\database\ListingReadScope::remember('point_unit:'.$owner,
            static fn(): array => ['unit' => self::normalize(ConfigService::get('recharge', 'point_unit', self::DEFAULT_UNIT))])['unit'];
    }

    public static function normalize($value): string
    {
        $unit = trim((string)$value);
        if ($unit === '') {
            return self::DEFAULT_UNIT;
        }
        return mb_substr($unit, 0, 12);
    }

    public static function insufficientAction(): string
    {
        $owner = \app\common\enum\AdminTerminalEnum::isPlatform() ? 'platform' : 'tenant:'.(int)request()->tenantId;
        return \app\common\service\database\ListingReadScope::remember('insufficient_points_action:'.$owner,
            static fn(): array => ['action' => self::normalizeInsufficientAction(
                ConfigService::get('recharge', 'insufficient_points_action', self::INSUFFICIENT_ACTION_CONFIRM)
            )])['action'];
    }

    public static function normalizeInsufficientAction($value): string
    {
        return trim((string)$value) === self::INSUFFICIENT_ACTION_REDIRECT
            ? self::INSUFFICIENT_ACTION_REDIRECT
            : self::INSUFFICIENT_ACTION_CONFIRM;
    }

    public static function config(): array
    {
        return [
            'point_unit' => self::unit(),
            'insufficient_points_action' => self::insufficientAction(),
        ];
    }
}
