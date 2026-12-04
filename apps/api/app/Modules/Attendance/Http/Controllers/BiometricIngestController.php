<?php

namespace App\Modules\Attendance\Http\Controllers;

use App\Modules\Attendance\Application\ClockIngestion;
use App\Modules\Attendance\Application\DeviceRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

/**
 * ASI-7 · Entrada de marcas desde un reloj o un conector de terceros (formato publicado en
 * docs/integraciones/relojes-biometricos.md). Sin sesión: credencial del dispositivo en X-Device-Token.
 * Acepta JSON (punches: [{device_user_id, punched_at, kind?}]) o el archivo del reloj (multipart «file», con el
 * conector del dispositivo). Reenviar lo mismo no duplica.
 */
final class BiometricIngestController
{
    public function __construct(private readonly DeviceRegistry $devices, private readonly ClockIngestion $ingestion) {}

    public function store(Request $request, string $deviceId): JsonResponse
    {
        $device = $this->devices->authenticate($request, $deviceId);
        if ($request->hasFile('file')) {
            $request->validate(['file' => ['required', 'file', 'max:10240']]);
            /** @var UploadedFile $file */
            $file = $request->file('file');
            $marks = $this->ingestion->parser($device)->parse((string) file_get_contents((string) $file->getRealPath()));

            return response()->json(['data' => $this->ingestion->ingest($device, $marks, 'file', 'file:'.$device->code.':'.mb_substr($file->getClientOriginalName(), 0, 80), null)]);
        }
        $input = $request->validate([
            'punches' => ['required', 'array', 'min:1', 'max:5000'],
            'punches.*.device_user_id' => ['required', 'string', 'max:50'],
            'punches.*.punched_at' => ['required', 'string', 'max:40'],
            'punches.*.kind' => ['sometimes', 'nullable', 'string', 'max:20'],
        ]);
        $marks = [];
        foreach (array_values((array) $input['punches']) as $i => $p) {
            $marks[] = (array) $p + ['line' => $i + 1];
        }

        return response()->json(['data' => $this->ingestion->ingest($device, $marks, 'api', 'api:'.$device->code, null)]);
    }
}
