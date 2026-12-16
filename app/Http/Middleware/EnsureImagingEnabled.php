<?php

namespace App\Http\Middleware;

use App\Repositories\ClinicSettingRepository;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses every 3D Imaging request while the clinic has the feature off (the
 * default, and what a missing setting means). Scans and plans are kept.
 */
class EnsureImagingEnabled
{
    public function __construct(private ClinicSettingRepository $settings)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $setting = $this->settings->getByKey(ClinicSettingRepository::ENABLE_3D_IMAGING_KEY);

        if (!$setting || $setting->is_active === false || $setting->getValue() !== true) {
            return response()->json([
                'success' => false,
                'message' => '3D Imaging is not enabled for this clinic.',
                'message_ar' => 'الأشعة ثلاثية الأبعاد غير مفعّلة لهذه العيادة.',
                'code' => 'imaging_disabled',
            ], 403);
        }

        return $next($request);
    }
}
