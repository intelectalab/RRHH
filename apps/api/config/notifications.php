<?php

/**
 * NOT-1 · Catálogo de tipos de aviso.
 *  - variables: las únicas que admite la plantilla (se validan al editarla).
 *  - link: pantalla donde se resuelve; {variables} se reemplazan.
 *  - channels: canales que el tipo usa por defecto (el usuario puede apagar los no obligatorios).
 *  - mandatory: RN-NOT-05, el usuario no puede desactivar el aviso en la aplicación.
 *  - urgent: no se difiere por el horario de silencio (RN-NOT-03).
 * RN-NOT-02: los textos para canales externos no llevan sueldos, salud ni denuncias: solo el aviso y el enlace.
 */
return [
    // Canales con adaptador en el motor de avisos. Push (NOT-4) sale solo a quien registró un dispositivo
    // y no lo apagó en sus preferencias; SMS y WhatsApp sirven al aviso corto sin correo (NOT-5).
    'channels' => ['in_app', 'email', 'push'],

    // NOT-4 · Web Push: clave pública VAPID (la privada vive solo en el proveedor real).
    'push' => ['vapid_public_key' => env('PUSH_VAPID_PUBLIC_KEY')],

    'categories' => [
        'approval.pending' => ['variables' => ['requester', 'type', 'level'], 'link' => '/aprobaciones?id={approval_request_id}', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'approval.reminder' => ['variables' => ['requester', 'type'], 'link' => '/aprobaciones?id={approval_request_id}', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'approval.escalated' => ['variables' => ['requester', 'type'], 'link' => '/aprobaciones?id={approval_request_id}', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'approval.approved' => ['variables' => ['type'], 'link' => '/aprobaciones?id={approval_request_id}', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'approval.rejected' => ['variables' => ['type', 'reason'], 'link' => '/aprobaciones?id={approval_request_id}', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'task.assigned' => ['variables' => ['title', 'due_on'], 'link' => '/tareas?id={task_id}', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'task.overdue' => ['variables' => ['title', 'due_on'], 'link' => '/tareas?id={task_id}', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'automation.notice' => ['variables' => ['title', 'message'], 'link' => '/', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        // WFL-7 · Una regla con fallas seguidas avisa una vez a su responsable.
        'automation.failing' => ['variables' => ['rule', 'count', 'error'], 'link' => '/configuracion/automatizaciones', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => true],
        'automation.paused' => ['variables' => ['rule'], 'link' => '/configuracion/automatizaciones', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => true],
        // API-4 · RN-API-05 · Una suscripción de webhook que agotó los intentos avisa a los administradores.
        'webhook.failing' => ['variables' => ['endpoint', 'url', 'count'], 'link' => '/configuracion/api?tab=webhooks', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => true],
        'account.security' => ['variables' => ['event'], 'link' => '/', 'channels' => ['in_app', 'email'], 'mandatory' => true, 'urgent' => true],
        'organization.suspended' => ['variables' => ['reason', 'retention_until'], 'link' => '/', 'channels' => ['in_app', 'email'], 'mandatory' => true, 'urgent' => true],
        'organization.reactivated' => ['variables' => ['reason', 'retention_until'], 'link' => '/', 'channels' => ['in_app', 'email'], 'mandatory' => true, 'urgent' => true],
        'organization.activated' => ['variables' => ['reason', 'retention_until'], 'link' => '/', 'channels' => ['in_app', 'email'], 'mandatory' => true, 'urgent' => true],
        'organization.cancelled' => ['variables' => ['reason', 'retention_until'], 'link' => '/', 'channels' => ['in_app', 'email'], 'mandatory' => true, 'urgent' => true],
        // NOT-3: la dirección de correo de una persona rebotó; RRHH la corrige o la reactiva.
        'notifications.email_bounced' => ['variables' => ['user', 'reason'], 'link' => '/configuracion/mensajes?vista=entregas&estado=bounced', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        // SAS-11: comprobante del SaaS emitido, por vencer o vencido (a los administradores de la organización).
        'billing.invoice_issued' => ['variables' => ['number', 'total', 'due_on'], 'link' => '/configuracion/facturacion', 'channels' => ['in_app', 'email'], 'mandatory' => true, 'urgent' => false],
        'billing.due_soon' => ['variables' => ['number', 'total', 'due_on'], 'link' => '/configuracion/facturacion', 'channels' => ['in_app', 'email'], 'mandatory' => true, 'urgent' => false],
        'billing.overdue' => ['variables' => ['number', 'total', 'due_on', 'suspend_on'], 'link' => '/configuracion/facturacion', 'channels' => ['in_app', 'email'], 'mandatory' => true, 'urgent' => true],
        // BOL-2 · RN-BOL-01 · RN-BOL-03: boleta publicada en el portal y recordatorio del acuse pendiente (al titular).
        'payslips.published' => ['variables' => ['period'], 'link' => '/mi/boletas', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'payslips.acknowledgement_pending' => ['variables' => ['period'], 'link' => '/mi/boletas', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        // CUM-7 · RN-CUM-08 · RN-CUM-16: requerimiento asignado, por vencer, vencido; casilla sin revisión diaria.
        'compliance.notice_assigned' => ['variables' => ['reference', 'company', 'due_on'], 'link' => '/cumplimiento/casilla', 'channels' => ['in_app', 'email'], 'mandatory' => true, 'urgent' => false],
        'compliance.notice_due' => ['variables' => ['reference', 'company', 'due_on'], 'link' => '/cumplimiento/casilla', 'channels' => ['in_app', 'email'], 'mandatory' => true, 'urgent' => true],
        'compliance.notice_overdue' => ['variables' => ['reference', 'company', 'due_on'], 'link' => '/cumplimiento/casilla', 'channels' => ['in_app', 'email'], 'mandatory' => true, 'urgent' => true],
        'compliance.mailbox_unchecked' => ['variables' => ['company', 'days'], 'link' => '/cumplimiento/casilla', 'channels' => ['in_app', 'email'], 'mandatory' => true, 'urgent' => true],
        // SIN-3 · SIN-4 · Cupo de licencia sindical excedido; convenio por vencer.
        'unions.leave_exceeded' => ['variables' => ['employee', 'used', 'granted', 'year'], 'link' => '/relaciones-laborales', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'unions.agreement_expiring' => ['variables' => ['agreement', 'union', 'valid_to'], 'link' => '/relaciones-laborales', 'channels' => ['in_app', 'email'], 'mandatory' => true, 'urgent' => false],
        // PRI-2 · PRI-4 · Solicitud de derechos por vencer; plazo de notificación de un incidente por vencer.
        'privacy.request_due' => ['variables' => ['kind', 'due_on', 'days'], 'link' => '/cumplimiento/privacidad', 'channels' => ['in_app', 'email'], 'mandatory' => true, 'urgent' => false],
        'integration.paused' => ['variables' => ['integration', 'failures'], 'link' => '/configuracion/integraciones', 'channels' => ['in_app', 'email'], 'mandatory' => true, 'urgent' => true],
        'privacy.incident_due' => ['variables' => ['incident', 'due_at'], 'link' => '/cumplimiento/privacidad', 'channels' => ['in_app', 'email'], 'mandatory' => true, 'urgent' => true],
        'payroll.obligation_due' => ['variables' => ['obligation', 'company', 'due_on'], 'link' => '/nomina/obligaciones', 'channels' => ['in_app', 'email'], 'mandatory' => true, 'urgent' => false],
        'payroll.obligation_overdue' => ['variables' => ['obligation', 'company', 'due_on'], 'link' => '/nomina/obligaciones', 'channels' => ['in_app', 'email'], 'mandatory' => true, 'urgent' => true],
        // PAR-4 · PAR-7 · RN-PAR-06: se publicó una actualización normativa (y si toca un periodo abierto, simularlo).
        'payroll.legal_update' => ['variables' => ['title', 'legal_source', 'valid_from', 'open_periods'], 'link' => '/nomina/parametros?vista=novedades', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'payroll.legal_update_open_period' => ['variables' => ['title', 'legal_source', 'valid_from', 'open_periods'], 'link' => '/nomina/parametros?vista=novedades', 'channels' => ['in_app', 'email'], 'mandatory' => true, 'urgent' => false],
        // SAS-6 · RN-SAS-02 · RN-SAS-03: el consumo se acerca al tope del plan o llega a él.
        'limits.warning' => ['variables' => ['metric', 'current', 'limit', 'percent'], 'link' => '/configuracion/consumo', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        // COL-6: un hijo derechohabiente cumplió la mayoría de edad; RRHH lo revisa en la ficha.
        'people.dependent_majority' => ['variables' => ['employee'], 'link' => '/personas/colaboradores/{employment_id}', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        // COL-8 · RN-COL-11: se registró o cambió la cuenta de pago del titular (solo los últimos dígitos).
        'people.bank_account_requested' => ['variables' => ['last4'], 'link' => '/', 'channels' => ['in_app', 'email'], 'mandatory' => true, 'urgent' => true],
        'people.bank_account_changed' => ['variables' => ['last4'], 'link' => '/', 'channels' => ['in_app', 'email'], 'mandatory' => true, 'urgent' => true],
        // UI-11 · Exportación grande generada en segundo plano: lista para descargar o fallida (a quien la pidió).
        'exports.ready' => ['variables' => ['resource', 'rows'], 'link' => '/exportaciones', 'channels' => ['in_app'], 'mandatory' => false, 'urgent' => false],
        'exports.failed' => ['variables' => ['resource'], 'link' => '/exportaciones', 'channels' => ['in_app'], 'mandatory' => false, 'urgent' => false],
        // RPT-2 · RN-RPT-07 · Reporte grande ejecutado en segundo plano: listo o fallido (a quien lo pidió).
        'reports.run_ready' => ['variables' => ['report', 'rows'], 'link' => '/analitica/reportes/ejecuciones/{run_id}', 'channels' => ['in_app'], 'mandatory' => false, 'urgent' => false],
        'reports.run_failed' => ['variables' => ['report'], 'link' => '/analitica/reportes/ejecuciones/{run_id}', 'channels' => ['in_app'], 'mandatory' => false, 'urgent' => false],
        // RPT-5 · Entrega programada: solo un enlace, nunca los datos (RN-RPT-03); por correo o por notificación según la programación.
        'reports.scheduled_ready' => ['variables' => ['report', 'owner', 'rows'], 'link' => '/analitica/reportes/ejecuciones/{run_id}', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'reports.scheduled_ready_in_app' => ['variables' => ['report', 'owner', 'rows'], 'link' => '/analitica/reportes/ejecuciones/{run_id}', 'channels' => ['in_app'], 'mandatory' => false, 'urgent' => false],
        // RPT-5 · Destinatario sin acceso al reporte: solo el aviso, sin enlace a los datos.
        'reports.scheduled_no_access' => ['variables' => ['report', 'owner'], 'link' => '/analitica/reportes', 'channels' => ['in_app'], 'mandatory' => false, 'urgent' => false],
        // RPT-5 · RN-RPT-04 · Entrega cancelada porque el destinatario cesó o está inactivo (al dueño).
        'reports.delivery_cancelled' => ['variables' => ['report', 'recipient'], 'link' => '/analitica/reportes', 'channels' => ['in_app'], 'mandatory' => false, 'urgent' => false],
        // MSS-4 · Cumpleaños y aniversario de ingreso de alguien del equipo (al jefe; solo el día, nunca la edad).
        'team.birthday' => ['variables' => ['employee', 'date'], 'link' => '/mi-equipo/fechas', 'channels' => ['in_app'], 'mandatory' => false, 'urgent' => false],
        'team.anniversary' => ['variables' => ['employee', 'date', 'years'], 'link' => '/mi-equipo/fechas', 'channels' => ['in_app'], 'mandatory' => false, 'urgent' => false],
        // CON-2: el periodo de prueba de un colaborador termina pronto; el jefe y RRHH lo revisan en la ficha.
        'contracts.probation_ending' => ['variables' => ['employee', 'ends_on'], 'link' => '/personas/colaboradores/{employment_id}', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        // CON-4 · RN-CON-04: un contrato vence pronto (con el acumulado frente al tope) o el acumulado se acerca al tope.
        'contracts.expiring' => ['variables' => ['employee', 'ends_on', 'days_left', 'explanation'], 'link' => '/personas/contratos', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        // CON-6 · Solicitud de teletrabajo cuyo plazo legal de respuesta vence pronto.
        // VAC-5 · Periodos vacacionales vencidos o por vencer (al jefe y a RRHH, una vez por periodo).
        'vacations.accumulation' => ['variables' => ['employee', 'explanation'], 'link' => '/tiempo/vacaciones/programacion', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        // ASI-3 · RN-ASI-07 · Marca de la app fuera de la geocerca: aviso al supervisor (de la cuadrilla o el jefe).
        'attendance.outside_geofence' => ['variables' => ['employee', 'time', 'distance'], 'link' => '/tiempo/marcaciones', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        // OKR-1 · OKR-4 · Objetivo por aprobar, en riesgo (al jefe) y sin actualizar (al dueño, RN-OKR-06).
        'objectives.approval_requested' => ['variables' => ['employee', 'objective'], 'link' => '/talento/objetivos', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'objectives.at_risk' => ['variables' => ['employee', 'objective', 'reason'], 'link' => '/talento/objetivos', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'objectives.stale' => ['variables' => ['objective', 'days'], 'link' => '/mi/objetivos', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        // ONB-5 · RN-ONB-08 · Tarea de onboarding vencida: recordatorio al responsable y aviso al jefe y a RRHH.
        'onboarding.task_overdue' => ['variables' => ['title', 'employee', 'days'], 'link' => '/pendientes', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'onboarding.task_escalated' => ['variables' => ['title', 'employee', 'days'], 'link' => '/personas/onboarding', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        // ONB-6 · RN-ONB-10 · Evaluación del periodo de prueba por hacer (al jefe) y por decidir (a RRHH).
        'onboarding.probation_review' => ['variables' => ['employee', 'ends_on'], 'link' => '/personas/onboarding', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'onboarding.probation_to_decide' => ['variables' => ['employee', 'ends_on', 'recommendation'], 'link' => '/personas/onboarding', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        // FBK-1 · FBK-2 · RN-FBK-06 · Compromiso de un 1:1 vencido y 1:1 sin realizar dentro de su frecuencia.
        'one_on_ones.commitment_overdue' => ['variables' => ['commitment', 'due_on'], 'link' => '/talento/conversaciones', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'one_on_ones.reminder' => ['variables' => ['person', 'days'], 'link' => '/talento/conversaciones', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        // FBK-3 · Solicitud de feedback (a quien se le pide) y feedback recibido (a quien lo recibe).
        'feedback.requested' => ['variables' => ['requester', 'about'], 'link' => '/talento/conversaciones', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'feedback.received' => ['variables' => ['author'], 'link' => '/talento/conversaciones', 'channels' => ['in_app'], 'mandatory' => false, 'urgent' => false],
        // BNF-3 · Decisión de RRHH sobre una inscripción a un beneficio (al colaborador).
        'benefit.enrollment_decided' => ['variables' => ['benefit', 'decision'], 'link' => '/mi/beneficios', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        // REC-2 · Reconocimiento recibido (a los reconocidos y a sus jefes) · REC-3 · RN-REC-03 · ocultado por moderación (al autor).
        'recognition.received' => ['variables' => ['giver', 'recipients', 'value'], 'link' => '/mi/reconocimientos', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'recognition.hidden' => ['variables' => ['reason'], 'link' => '/mi/reconocimientos', 'channels' => ['in_app'], 'mandatory' => false, 'urgent' => false],
        // CMP-3 · Habilidad declarada por validar (al jefe) y certificación por vencer o validación por renovar (RN-CMP-06).
        'skills.validation_requested' => ['variables' => ['employee', 'skill'], 'link' => '/talento/competencias', 'channels' => ['in_app'], 'mandatory' => false, 'urgent' => false],
        'skills.expiring' => ['variables' => ['employee', 'skill', 'date'], 'link' => '/mi/habilidades', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        // ACT-2 · Activo asignado (acta por firmar) · ACT-5 · Entrega de EPP por firmar (al colaborador).
        'asset.assigned' => ['variables' => ['asset'], 'link' => '/mi/activos', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'ppe.delivery_to_sign' => ['variables' => ['date'], 'link' => '/mi/activos', 'channels' => ['in_app'], 'mandatory' => false, 'urgent' => false],
        // GAS-3 · Informe enviado (al jefe) y decisión sobre el informe (al colaborador).
        'expense.submitted' => ['variables' => ['employee', 'number'], 'link' => '/nomina/gastos', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'expense.decided' => ['variables' => ['number', 'decision'], 'link' => '/mi/gastos', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        // GAS-4 · Anticipo solicitado (al jefe) y decidido o entregado (al colaborador) · GAS-5 · RN-GAS-05 · vencido (colaborador y jefe).
        'advance.requested' => ['variables' => ['employee', 'destination'], 'link' => '/nomina/gastos', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'advance.decided' => ['variables' => ['decision'], 'link' => '/mi/gastos', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'advance.overdue' => ['variables' => ['employee', 'date'], 'link' => '/mi/gastos', 'channels' => ['in_app', 'email'], 'mandatory' => true, 'urgent' => false],
        // LMS-5 · LMS-6 · LMS-4 · Cursos asignados, por vencer y vencidos (RN-LMS-02) y certificados por vencer (RN-LMS-03).
        'learning.course_assigned' => ['variables' => ['course', 'due_on'], 'link' => '/mi/cursos', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'learning.course_due_soon' => ['variables' => ['course', 'due_on'], 'link' => '/mi/cursos', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'learning.course_overdue' => ['variables' => ['course', 'employee', 'due_on'], 'link' => '/mi/cursos', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => true],
        'learning.certificate_expiring' => ['variables' => ['certificate', 'employee', 'date'], 'link' => '/mi/cursos', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        // ENC-3 · Invitación y recordatorio a responder (sin decir si la persona respondió ni qué); ENC-7 · RN-ENC-10:
        // plan de acción vencido sin avance (al responsable y a RRHH).
        // DEN · DIS · Avisos sin contenido del caso: solo su número (RN-DEN-03); los de denuncias, solo a asignados y receptores.
        'grievances.assigned' => ['variables' => ['case'], 'link' => '/cumplimiento/denuncias', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => true],
        'grievances.deadline_due' => ['variables' => ['case', 'deadline', 'due_on'], 'link' => '/cumplimiento/denuncias', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => true],
        'grievances.deadline_overdue' => ['variables' => ['case', 'deadline', 'due_on'], 'link' => '/cumplimiento/denuncias', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => true],
        'grievances.pending_admission' => ['variables' => ['count'], 'link' => '/cumplimiento/denuncias', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'grievances.reporter_message' => ['variables' => ['case'], 'link' => '/cumplimiento/denuncias', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'discipline.charge_notified' => ['variables' => ['case', 'due_on'], 'link' => '/mi/descargos', 'channels' => ['in_app', 'email'], 'mandatory' => true, 'urgent' => true],
        'discipline.defense_reminder' => ['variables' => ['case', 'due_on'], 'link' => '/mi/descargos', 'channels' => ['in_app', 'email'], 'mandatory' => true, 'urgent' => true],
        'discipline.defense_received' => ['variables' => ['case'], 'link' => '/cumplimiento/disciplina', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'discipline.measure_notified' => ['variables' => ['case'], 'link' => '/mi/descargos', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'discipline.reported' => ['variables' => ['case'], 'link' => '/cumplimiento/disciplina', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'surveys.invited' => ['variables' => ['survey', 'closes_on'], 'link' => '/mi/encuestas', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'surveys.reminder' => ['variables' => ['survey', 'closes_on'], 'link' => '/mi/encuestas', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'surveys.action_plan_overdue' => ['variables' => ['plan', 'due_on'], 'link' => '/experiencia/planes-de-accion', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        // TUR-6 · Turnos publicados, turno publicado cambiado o retirado (RN-TUR-05) e intercambios entre compañeros.
        'shifts.published' => ['variables' => ['from', 'to', 'days'], 'link' => '/mi/horario', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'shifts.changed' => ['variables' => ['date', 'shift', 'reason'], 'link' => '/mi/horario', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => true],
        'shifts.swap_requested' => ['variables' => ['employee', 'date'], 'link' => '/mi/horario', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'shifts.swap_decided' => ['variables' => ['date', 'outcome'], 'link' => '/mi/horario', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'remote_work.response_due' => ['variables' => ['employee', 'due_on'], 'link' => '/personas/teletrabajo', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        // ATS-5 · Tarea automática de una etapa para el reclutador; ATS-8 · aviso al jefe actual por una postulación interna.
        'recruiting.stage_task' => ['variables' => ['candidate', 'stage', 'task'], 'link' => '/talento/reclutamiento', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'recruiting.internal_application' => ['variables' => ['employee', 'title'], 'link' => '/', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'contracts.cap_approaching' => ['variables' => ['employee', 'ends_on', 'explanation'], 'link' => '/personas/contratos', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        // AUS-3: un descanso pasó a subsidio; quien gestiona subsidios presenta el reembolso (sin datos de salud).
        'absences.subsidy_started' => ['variables' => ['employee', 'days', 'starts_on'], 'link' => '/tiempo/subsidios', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        // DOC-2 · RN-DOC-09: un documento vence pronto o venció (al responsable y al titular); ME-12: uno entregado fue rechazado.
        'documents.expiring' => ['variables' => ['document', 'type', 'employee', 'expires_on', 'days_left'], 'link' => '/documentos/vencimientos', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'documents.expired' => ['variables' => ['document', 'type', 'employee', 'expires_on'], 'link' => '/documentos/vencimientos', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'documents.rejected' => ['variables' => ['document', 'type', 'reason'], 'link' => '/documentos/vencimientos', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        // DOC-3 · Documento solicitado al colaborador: lo entrega desde su portal.
        'documents.requested' => ['variables' => ['document', 'due_on', 'instructions'], 'link' => '/mi', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        // ESS-4: constancia por emitir (a RRHH), emitida o rechazada (al colaborador).
        // DOC-6: documento por firmar (al firmante de turno), firma completada o rechazada (a quien lo envió).
        'signatures.requested' => ['variables' => ['document'], 'link' => '/mi/firmas', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'signatures.completed' => ['variables' => ['document'], 'link' => '/documentos/firmas', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'signatures.declined' => ['variables' => ['document', 'signer', 'reason'], 'link' => '/documentos/firmas', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'certificates.requested' => ['variables' => ['certificate', 'employee'], 'link' => '/personas/constancias', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'certificates.issued' => ['variables' => ['certificate'], 'link' => '/mi/solicitudes', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        // AYU-4 · RN-AYU-04: artículo de la organización por revisar (al responsable).
        'help.article_review_due' => ['variables' => ['title', 'review_on'], 'link' => '/configuracion/ayuda', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        // DES-4 · DES-6: evaluación asignada, recordatorio (RN-DES-08) y resultados publicados.
        'performance.review_assigned' => ['variables' => ['cycle', 'evaluee', 'due_on'], 'link' => '/mi/evaluaciones', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'performance.review_reminder' => ['variables' => ['cycle', 'pending', 'due_on'], 'link' => '/mi/evaluaciones', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        // CIN-2 · CIN-3 · Publicación al segmento (solo aplicación o también correo), comunicado con lectura obligatoria,
        // recordatorio al destinatario y aviso al jefe (RN-CIN-07). CIN-4 · Evento cancelado (a los inscritos).
        'announcements.published' => ['variables' => ['title'], 'link' => '/mi/comunicaciones', 'channels' => ['in_app'], 'mandatory' => false, 'urgent' => false],
        'announcements.published_email' => ['variables' => ['title'], 'link' => '/mi/comunicaciones', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'announcements.ack_required' => ['variables' => ['title'], 'link' => '/mi/comunicaciones', 'channels' => ['in_app', 'email'], 'mandatory' => true, 'urgent' => false],
        'announcements.ack_reminder' => ['variables' => ['title'], 'link' => '/mi/comunicaciones', 'channels' => ['in_app', 'email'], 'mandatory' => true, 'urgent' => false],
        'announcements.ack_escalated' => ['variables' => ['title', 'employee'], 'link' => '/experiencia/comunicaciones', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'announcements.event_cancelled' => ['variables' => ['title', 'reason'], 'link' => '/mi/comunicaciones', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => true],
        'performance.results_published' => ['variables' => ['cycle'], 'link' => '/mi/evaluaciones', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'certificates.rejected' => ['variables' => ['certificate', 'reason'], 'link' => '/mi/solicitudes', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        // ESS-5: solicitud a RRHH nueva o respondida (a quien la atiende) y cambio de estado (al solicitante).
        'tickets.created' => ['variables' => ['number', 'subject', 'employee', 'category'], 'link' => '/personas/solicitudes', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'tickets.replied' => ['variables' => ['number', 'subject', 'employee', 'category'], 'link' => '/personas/solicitudes', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'tickets.updated' => ['variables' => ['number', 'subject', 'status'], 'link' => '/mi/solicitudes', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        // HSD-3 · HSD-2 · HSD-7: plazo por vencer o vencido (al responsable y al supervisor de la cola), cierre automático y valoración (al solicitante).
        'tickets.sla_warning' => ['variables' => ['number', 'subject', 'due_at', 'queue'], 'link' => '/personas/solicitudes', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => true],
        'tickets.sla_breached' => ['variables' => ['number', 'subject', 'due_at', 'queue'], 'link' => '/personas/solicitudes', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => true],
        'tickets.auto_closed' => ['variables' => ['number', 'subject'], 'link' => '/mi/solicitudes', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'tickets.satisfaction' => ['variables' => ['number', 'subject'], 'link' => '/mi/solicitudes', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        // SST-1 · SST-4 · SST-5 · SST-11: incidentes reportados, investigación asignada, medidas vencidas o escaladas, exámenes por vencer, sesiones convocadas y vacancias propuestas.
        'sst.incident_reported' => ['variables' => ['number', 'kind'], 'link' => '/sst/incidentes', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => true],
        'sst.investigation_assigned' => ['variables' => ['number'], 'link' => '/sst/incidentes', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'sst.corrective_action_overdue' => ['variables' => ['description', 'due_on'], 'link' => '/sst/medidas', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => true],
        'sst.corrective_action_escalated' => ['variables' => ['description', 'due_on', 'days'], 'link' => '/sst/medidas', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => true],
        'sst.exam_expiring' => ['variables' => ['employee', 'due_on'], 'link' => '/sst/examenes', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'sst.meeting_called' => ['variables' => ['date', 'kind'], 'link' => '/sst/comite', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'sst.vacancy_proposed' => ['variables' => ['employee', 'reason'], 'link' => '/sst/comite', 'channels' => ['in_app', 'email'], 'mandatory' => false, 'urgent' => false],
        'limits.reached' => ['variables' => ['metric', 'current', 'limit', 'percent'], 'link' => '/configuracion/consumo', 'channels' => ['in_app', 'email'], 'mandatory' => true, 'urgent' => true],
    ],

    /*
     * NOT-5 · Mensajes directos por SMS/WhatsApp que envían los módulos por App\Shared\Messaging\MessageSender
     * (no son avisos del centro de notificaciones ni tienen preferencias: siempre se envían).
     * Sus plantillas de WhatsApp requieren aprobación del proveedor; sin ella el mensaje sale por SMS.
     */
    'message_channels' => ['sms', 'whatsapp'],
    'messages' => [
        'identity.login_code' => ['variables' => ['code', 'minutes']],
        'identity.activation_code' => ['variables' => ['code', 'hours']],
        // RN-NOT-07: aviso corto a quien no tiene correo (título y enlace, sin datos sensibles).
        'notifications.notice' => ['variables' => ['title']],
        // COL-8 · RN-COL-11: aviso al celular del titular por un canal distinto al de la solicitud.
        'people.bank_account_requested' => ['variables' => ['last4']],
        'people.bank_account_changed' => ['variables' => ['last4']],
        // WHA-4 · Aviso al aprobador con WhatsApp vinculado: responde SI/NO con el código (sin datos sensibles).
        'whatsapp.approval_requested' => ['variables' => ['requester', 'from', 'to', 'days', 'code']],
    ],

    // Variables comunes disponibles en todas las plantillas.
    'common_variables' => ['name', 'organization', 'link'],
];
