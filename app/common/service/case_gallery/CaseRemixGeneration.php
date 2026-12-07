<?php
declare(strict_types=1);

namespace app\common\service\case_gallery;

use app\common\service\app\aigc_image\AigcImageService;
use app\common\service\app\aigc_video\AigcVideoService;

final class CaseRemixGeneration
{
    public static function estimate(int $tenant, string $kind, array $request, int $user): array
    {
        $params = CaseRemixTemplates::generation($tenant, $kind, $request, false, $brief, $user, true);
        return self::quote($tenant, $kind, $params, isset($request['case_remix']));
    }

    public static function prepareSubmission(int $tenant, string $kind, array $request, int $user, ?string &$brief): array
    {
        $brief = null;
        if (!isset($request['case_remix'])) return $request;

        // Revalidate the actual template and current sale price before recognition can incur a charge.
        $preflight = self::estimate($tenant, $kind, $request, $user);
        $checkPrice = isset($request['case_remix']['expected_points']);
        if ($checkPrice) CaseRemixTemplates::checkDisplayedPrice($request['case_remix'], $preflight);

        $params = CaseRemixTemplates::generation($tenant, $kind, $request, true, $brief, $user, true);
        // Recognition can change the compiled prompt. The final request still has to fit this model.
        $final = self::quote($tenant, $kind, $params, true);
        if ($checkPrice) CaseRemixTemplates::checkDisplayedPrice($request['case_remix'], $final);
        return $params;
    }

    private static function quote(int $tenant, string $kind, array $params, bool $remix): array
    {
        $estimate = static fn(): array => $kind === 'image'
            ? AigcImageService::estimate($tenant, $params)
            : AigcVideoService::estimate($tenant, $params);
        return $remix ? CaseRemixModelQuoteException::forCandidate($estimate) : $estimate();
    }
}
