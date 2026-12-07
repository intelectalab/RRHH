<?php

use App\Modules\Attendance\Http\Controllers\AttendanceCorrectionController;
use App\Modules\Attendance\Http\Controllers\AttendanceDayController;
use App\Modules\Attendance\Http\Controllers\AttendanceNetworkController;
use App\Modules\Attendance\Http\Controllers\AttendanceReportController;
use App\Modules\Attendance\Http\Controllers\BiometricIngestController;
use App\Modules\Attendance\Http\Controllers\CrewController;
use App\Modules\Attendance\Http\Controllers\GeofenceController;
use App\Modules\Attendance\Http\Controllers\KioskController;
use App\Modules\Attendance\Http\Controllers\MyAttendanceController;
use App\Modules\Attendance\Http\Controllers\OvertimeController;
use App\Modules\Attendance\Http\Controllers\PunchDeviceController;
use App\Modules\Attendance\Http\Controllers\TimeBankController;
use App\Modules\Attendance\Http\Controllers\TimePunchController;
use App\Modules\Attendance\Http\Controllers\UnmatchedPunchController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->middleware(['api', 'auth:ayni'])->group(function (): void {
    // ASI-1 · ASI-2 · ASI-6 · Marcaciones inalterables: no hay PATCH ni DELETE; la corrección es otra marca.
    Route::get('/time-punches', [TimePunchController::class, 'index'])->middleware('permission:time.punches.view');
    Route::post('/time-punches', [TimePunchController::class, 'store'])->middleware('permission:time.punches.create');
    Route::post('/time-punches/batch', [TimePunchController::class, 'batch'])->middleware('permission:time.punches.create');
    Route::get('/time-punches/{id}', [TimePunchController::class, 'show'])->middleware('permission:time.punches.view');
    Route::get('/time-punches/{id}/evidence', [TimePunchController::class, 'evidence'])->middleware('permission:time.punches.view');
    Route::post('/time-punches/{id}/correct', [TimePunchController::class, 'correct'])->middleware('permission:time.attendance_corrections.approve');

    // ASI-2 · ASI-4 · Asistencia propia: el día, el QR rotativo y el PIN del kiosko.
    Route::get('/me/attendance/today', [MyAttendanceController::class, 'today'])->middleware('permission:time.punches.view');
    Route::get('/me/attendance/qr', [MyAttendanceController::class, 'qr'])->middleware('permission:time.punches.create');
    Route::put('/me/attendance/pin', [MyAttendanceController::class, 'pin'])->middleware('permission:time.punches.create');
    // ASI-3 · Marcación desde la app (PWA) y consentimiento para la selfie (ADR 0036).
    Route::post('/me/attendance/app-punches', [MyAttendanceController::class, 'appPunch'])->middleware('permission:time.punches.create');
    Route::post('/me/attendance/selfie-consent', [MyAttendanceController::class, 'grantSelfieConsent'])->middleware('permission:time.punches.create');
    Route::post('/me/attendance/selfie-consent/revoke', [MyAttendanceController::class, 'revokeSelfieConsent'])->middleware('permission:time.punches.create');

    // ASI-2 · Redes permitidas para la marcación web.
    Route::get('/attendance-networks', [AttendanceNetworkController::class, 'index'])->middleware('permission:time.devices.view');
    Route::post('/attendance-networks', [AttendanceNetworkController::class, 'store'])->middleware('permission:time.devices.create');
    Route::get('/attendance-networks/{id}', [AttendanceNetworkController::class, 'show'])->middleware('permission:time.devices.view');
    Route::patch('/attendance-networks/{id}', [AttendanceNetworkController::class, 'update'])->middleware('permission:time.devices.update');

    // ASI-3 · Geocercas de sede y puntos de trabajo.
    Route::get('/geofences', [GeofenceController::class, 'index'])->middleware('permission:time.geofences.view');
    Route::post('/geofences', [GeofenceController::class, 'store'])->middleware('permission:time.geofences.create');
    Route::get('/geofences/{id}', [GeofenceController::class, 'show'])->middleware('permission:time.geofences.view');
    Route::patch('/geofences/{id}', [GeofenceController::class, 'update'])->middleware('permission:time.geofences.update');
    Route::post('/geofences/{id}/archive', [GeofenceController::class, 'archive'])->middleware('permission:time.geofences.archive');
    Route::post('/geofences/{id}/restore', [GeofenceController::class, 'restore'])->middleware('permission:time.geofences.restore');

    // ASI-5 · Cuadrillas de campo: RRHH las arma; el supervisor marca a sus integrantes vigentes.
    Route::get('/attendance-crews', [CrewController::class, 'index'])->middleware('permission:time.crews.view');
    Route::post('/attendance-crews', [CrewController::class, 'store'])->middleware('permission:time.crews.create');
    Route::get('/attendance-crews/{id}', [CrewController::class, 'show'])->middleware('permission:time.crews.view');
    Route::patch('/attendance-crews/{id}', [CrewController::class, 'update'])->middleware('permission:time.crews.update');
    Route::post('/attendance-crews/{id}/archive', [CrewController::class, 'archive'])->middleware('permission:time.crews.archive');
    Route::post('/attendance-crews/{id}/restore', [CrewController::class, 'restore'])->middleware('permission:time.crews.restore');
    Route::post('/attendance-crews/{id}/members', [CrewController::class, 'addMember'])->middleware('permission:time.crews.update');
    Route::post('/attendance-crews/{id}/members/{member_id}/end', [CrewController::class, 'endMember'])->middleware('permission:time.crews.update');
    Route::post('/attendance-crews/{id}/punches', [CrewController::class, 'punch'])->middleware('permission:time.punches.create_for_crew');
    Route::get('/me/crews', [CrewController::class, 'mine'])->middleware('permission:time.punches.create_for_crew');

    // ASI-4 · ASI-7 · Dispositivos de marcación, su credencial, el mapeo de usuarios del reloj y su archivo de marcas.
    Route::get('/punch-devices', [PunchDeviceController::class, 'index'])->middleware('permission:time.devices.view');
    Route::post('/punch-devices', [PunchDeviceController::class, 'store'])->middleware('permission:time.devices.create');
    Route::get('/punch-devices/{id}', [PunchDeviceController::class, 'show'])->middleware('permission:time.devices.view');
    Route::patch('/punch-devices/{id}', [PunchDeviceController::class, 'update'])->middleware('permission:time.devices.update');
    Route::post('/punch-devices/{id}/disable', [PunchDeviceController::class, 'disable'])->middleware('permission:time.devices.disable');
    Route::post('/punch-devices/{id}/enable', [PunchDeviceController::class, 'enable'])->middleware('permission:time.devices.enable');
    Route::post('/punch-devices/{id}/rotate-token', [PunchDeviceController::class, 'rotateToken'])->middleware('permission:time.devices.update');
    Route::get('/punch-devices/{id}/user-maps', [PunchDeviceController::class, 'userMaps'])->middleware('permission:time.devices.view');
    Route::post('/punch-devices/{id}/user-maps', [PunchDeviceController::class, 'saveUserMap'])->middleware('permission:time.devices.update');
    Route::post('/punch-devices/{id}/punch-file', [PunchDeviceController::class, 'punchFile'])->middleware('permission:time.devices.update');

    // ASI-8 · ASI-9 · Asistencia diaria calculada, incidencias y regularizaciones.
    Route::get('/attendance-days', [AttendanceDayController::class, 'index'])->middleware('permission:time.attendance_days.view');
    Route::post('/attendance-days/recalculate', [AttendanceDayController::class, 'recalculateRange'])->middleware('permission:time.attendance_days.recalculate');
    Route::get('/attendance-days/{id}', [AttendanceDayController::class, 'show'])->middleware('permission:time.attendance_days.view');
    Route::post('/attendance-days/{id}/recalculate', [AttendanceDayController::class, 'recalculate'])->middleware('permission:time.attendance_days.recalculate');
    Route::post('/attendance-days/{id}/justify', [AttendanceDayController::class, 'justify'])->middleware('permission:time.attendance_days.justify');
    Route::get('/attendance-incidents', [AttendanceDayController::class, 'incidents'])->middleware('permission:time.attendance_days.view');
    Route::get('/attendance-corrections', [AttendanceCorrectionController::class, 'index'])->middleware('permission:time.attendance_days.view');
    Route::post('/attendance-corrections', [AttendanceCorrectionController::class, 'store'])->middleware('permission:time.attendance_corrections.create');
    Route::get('/attendance-corrections/{id}', [AttendanceCorrectionController::class, 'show'])->middleware('permission:time.attendance_days.view');
    Route::post('/attendance-corrections/{id}/approve', [AttendanceCorrectionController::class, 'approve'])->middleware('permission:time.attendance_corrections.approve');
    Route::post('/attendance-corrections/{id}/reject', [AttendanceCorrectionController::class, 'reject'])->middleware('permission:time.attendance_corrections.approve');
    Route::post('/attendance-corrections/{id}/cancel', [AttendanceCorrectionController::class, 'cancel'])->middleware('permission:time.attendance_corrections.create');

    // ASI-8 · RN-ASI-13 · Cierre de la asistencia por periodo de planilla. ASI-10 · Tablero y registro legal.
    Route::get('/attendance-periods/{period}', [AttendanceReportController::class, 'period'])->middleware('permission:time.attendance_days.view');
    Route::post('/attendance-periods/{period}/close', [AttendanceReportController::class, 'close'])->middleware('permission:time.attendance_days.close');
    Route::post('/attendance-periods/{period}/reopen', [AttendanceReportController::class, 'reopen'])->middleware('permission:time.attendance_days.reopen');
    Route::get('/attendance-dashboard', [AttendanceReportController::class, 'dashboard'])->middleware('permission:time.attendance_days.view');
    Route::get('/attendance-legal-register', [AttendanceReportController::class, 'legalRegister'])->middleware('permission:time.attendance_days.export_legal');

    // BHO-1 · BHO-2 · Horas extra: solicitudes, sobretiempo calificado y decisión sobre lo detectado.
    Route::get('/overtime-requests', [OvertimeController::class, 'index'])->middleware('permission:time.overtime_requests.view');
    Route::post('/overtime-requests', [OvertimeController::class, 'store'])->middleware('permission:time.overtime_requests.create');
    Route::get('/overtime-requests/{id}', [OvertimeController::class, 'show'])->middleware('permission:time.overtime_requests.view');
    Route::post('/overtime-requests/{id}/approve', [OvertimeController::class, 'approve'])->middleware('permission:time.overtime_requests.approve');
    Route::post('/overtime-requests/{id}/reject', [OvertimeController::class, 'reject'])->middleware('permission:time.overtime_requests.reject');
    Route::post('/overtime-requests/{id}/cancel', [OvertimeController::class, 'cancel'])->middleware('permission:time.overtime_requests.cancel');
    Route::get('/overtime-records', [OvertimeController::class, 'records'])->middleware('permission:time.overtime_requests.view');
    Route::post('/overtime-records/approve', [OvertimeController::class, 'approveDetected'])->middleware('permission:time.overtime_requests.approve');
    Route::post('/overtime-records/reject', [OvertimeController::class, 'rejectDetected'])->middleware('permission:time.overtime_requests.reject');
    // BHO-3 · BHO-5 · Bolsa de horas (libro de solo inserción), saldos, la propia y el reporte de sobretiempo.
    Route::get('/time-bank-movements', [TimeBankController::class, 'index'])->middleware('permission:time.time_bank.view');
    Route::post('/time-bank-movements', [TimeBankController::class, 'store'])->middleware('permission:time.time_bank.create');
    Route::get('/time-bank-balances', [TimeBankController::class, 'balances'])->middleware('permission:time.time_bank.view');
    Route::get('/me/time-bank', [TimeBankController::class, 'mine'])->middleware('permission:time.time_bank.view');
    Route::get('/overtime-report', [TimeBankController::class, 'report'])->middleware('permission:time.overtime_requests.view');

    // ASI-7 · Bandeja de marcas de reloj sin mapear.
    Route::get('/attendance-unmatched-punches', [UnmatchedPunchController::class, 'index'])->middleware('permission:time.devices.view');
    Route::post('/attendance-unmatched-punches/{id}/resolve', [UnmatchedPunchController::class, 'resolve'])->middleware('permission:time.attendance_corrections.approve');
    Route::post('/attendance-unmatched-punches/{id}/discard', [UnmatchedPunchController::class, 'discard'])->middleware('permission:time.attendance_corrections.approve');
});

// ASI-4 · ASI-7 · Rutas del dispositivo: sin sesión de usuario; credencial del dispositivo (X-Device-Token) y
// organización por el host. Límite de frecuencia por dispositivo.
Route::prefix('api/v1')->middleware(['api', 'throttle:120,1'])->group(function (): void {
    Route::get('/kiosk/{device_id}', [KioskController::class, 'show']);
    Route::post('/kiosk/{device_id}/punches', [KioskController::class, 'punch']);
    Route::post('/integrations/biometric/{device_id}/punches', [BiometricIngestController::class, 'store']);
});
