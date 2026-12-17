<?php

namespace App\Shared\Outbox;

use InvalidArgumentException;

final class DomainEventTypes
{
    // Empleo / Colaborador
    public const EMPLOYEE_HIRED = 'employee.hired.v1';

    public const EMPLOYEE_UPDATED = 'employee.updated.v1';

    // CPT-1 · CPT-2 · Conceptos de planilla: alta, publicación de una versión con vigencia y retiro (M-CPT §11).
    public const PAYROLL_CONCEPT_CREATED = 'payroll_concept.created.v1';

    public const PAYROLL_CONCEPT_VERSION_PUBLISHED = 'payroll_concept.version_published.v1';

    public const PAYROLL_CONCEPT_ARCHIVED = 'payroll_concept.archived.v1';

    public const EMPLOYEE_TERMINATED = 'employee.terminated.v1';

    public const EMPLOYEE_COMPENSATION_CHANGED = 'employment.compensation_changed.v1';

    // COL-2 · ME-01: activación del ingreso (manual o por la fecha) y anulación de un ingreso que no empezó.
    public const EMPLOYMENT_ACTIVATED = 'employment.activated.v1';

    public const EMPLOYEE_HIRE_CANCELLED = 'employee.hire_cancelled.v1';

    // CON-2 · CON-3 · ME-11: ciclo del contrato (envío, emisión con documento, firma, inicio, renovación,
    // adenda, vencimiento sin regularizar, término, anulación) y aviso del fin del periodo de prueba.
    public const CONTRACT_CREATED = 'contract.created.v1';

    public const CONTRACT_ISSUED = 'contract.issued.v1';

    public const CONTRACT_SIGNED = 'contract.signed.v1';

    public const CONTRACT_STARTED = 'contract.started.v1';

    public const CONTRACT_RENEWED = 'contract.renewed.v1';

    public const CONTRACT_AMENDED = 'contract.amended.v1';

    public const CONTRACT_EXPIRED = 'contract.expired.v1';

    public const CONTRACT_TERMINATED = 'contract.terminated.v1';

    public const CONTRACT_VOIDED = 'contract.voided.v1';

    public const CONTRACT_PROBATION_ENDING = 'contract.probation_ending.v1';

    // CON-4 · RN-CON-04: vencimiento próximo y tope acumulado cercano.
    public const CONTRACT_EXPIRING = 'contract.expiring.v1';

    public const CONTRACT_CAP_APPROACHING = 'contract.cap_approaching.v1';

    /** MSS-4 · Un cumpleaños o aniversario de un integrante del equipo se acerca (recordatorio al jefe). */
    public const TEAM_KEY_DATE_UPCOMING = 'team.key_date_upcoming.v1';

    // COL-10 · COL-11 · ME-01: reingreso y cese (registro, reversión) de la relación laboral.
    public const EMPLOYEE_REHIRED = 'employee.rehired.v1';

    // HSD-2 a HSD-7 · Mesa de ayuda de RRHH (M-HSD §11): incumplimiento de SLA, cierre y valoración.
    public const TICKET_SLA_BREACHED = 'ticket.sla_breached.v1';

    public const TICKET_CLOSED = 'ticket.closed.v1';

    public const TICKET_RATED = 'ticket.rated.v1';

    // CAR-1 a CAR-7 · Desarrollo, carrera, sucesión y revisión de talento (M-CAR §11).
    public const DEVELOPMENT_PLAN_CREATED = 'development_plan.created.v1';

    public const DEVELOPMENT_PLAN_ACTION_ADDED = 'development_plan.action_added.v1';

    public const DEVELOPMENT_PLAN_COMPLETED = 'development_plan.completed.v1';

    public const SUCCESSION_UPDATED = 'succession.updated.v1';

    public const TALENT_REVIEW_CLOSED = 'talent_review.closed.v1';

    // ENC-1 a ENC-8 · Encuestas, clima y eNPS (ME-30). Ningún evento lleva la identidad de quien respondió una encuesta anónima.
    public const SURVEY_SCHEDULED = 'survey.scheduled.v1';

    public const SURVEY_LAUNCHED = 'survey.launched.v1';

    public const SURVEY_RESPONSE_SUBMITTED = 'survey.response_submitted.v1';

    public const SURVEY_CLOSED = 'survey.closed.v1';

    /** DEN-8 · Comunicación a la autoridad de trabajo preparada con su plazo (sin identidades). */
    public const GRIEVANCE_AUTHORITY_COMMUNICATION_PREPARED = 'grievance.authority_communication_prepared.v1';

    /** DEN-8 · Comunicación a la autoridad presentada con su cargo. */
    public const GRIEVANCE_AUTHORITY_COMMUNICATION_FILED = 'grievance.authority_communication_filed.v1';

    /** DIS-3 · Medida disciplinaria notificada al trabajador. */
    public const DISCIPLINARY_MEASURE_NOTIFIED = 'discipline.measure_notified.v1';

    /** DIS-3 · RN-DIS-06 · Despido decidido y notificado: la salida se inicia con ese motivo. */
    public const DISCIPLINARY_DISMISSAL_DECIDED = 'discipline.dismissal_decided.v1';

    public const SURVEY_RESULTS_PUBLISHED = 'survey.results_published.v1';

    public const SURVEY_ARCHIVED = 'survey.archived.v1';

    public const SURVEY_INVITATION_SENT = 'survey.invitation_sent.v1';

    public const ACTION_PLAN_CREATED = 'action_plan.created.v1';

    public const ACTION_PLAN_COMPLETED = 'action_plan.completed.v1';

    public const ACTION_PLAN_OVERDUE = 'action_plan.overdue.v1';

    // OKR-1 a OKR-4 · Objetivos (ME-27).
    public const OBJECTIVE_CREATED = 'objective.created.v1';

    public const OBJECTIVE_APPROVED = 'objective.approved.v1';

    public const OBJECTIVE_UPDATED = 'objective.updated.v1';

    public const OBJECTIVE_AT_RISK = 'objective.at_risk.v1';

    public const OBJECTIVE_CLOSED = 'objective.closed.v1';

    public const OBJECTIVE_CANCELLED = 'objective.cancelled.v1';

    public const OBJECTIVE_STALE = 'objective.stale.v1';

    // CMP-1 a CMP-4 · Competencias y habilidades.
    public const COMPETENCY_LEVEL_RECORDED = 'competency.level_recorded.v1';

    public const JOB_PROFILE_REQUIREMENTS_CHANGED = 'job_profile.requirements_changed.v1';

    public const SKILL_DECLARED = 'skill.declared.v1';

    public const SKILL_VALIDATED = 'skill.validated.v1';

    public const SKILL_CERTIFICATION_EXPIRING = 'skill.certification_expiring.v1';

    public const COURSE_PUBLISHED = 'course.published.v1';

    public const COURSE_ASSIGNED = 'course.assigned.v1';

    public const ENROLLMENT_STARTED = 'enrollment.started.v1';

    public const COURSE_COMPLETED = 'course.completed.v1';

    public const COURSE_EXPIRED = 'course.expired.v1';

    public const ENROLLMENT_CANCELLED = 'enrollment.cancelled.v1';

    public const CERTIFICATE_ISSUED = 'certificate.issued.v1';

    // CIN-1 a CIN-4 · Comunicación interna.
    public const ANNOUNCEMENT_PUBLISHED = 'announcement.published.v1';

    public const ANNOUNCEMENT_READ = 'announcement.read.v1';

    public const ANNOUNCEMENT_ACKNOWLEDGED = 'announcement.acknowledged.v1';

    public const POLICY_PUBLISHED = 'policy.published.v1';

    public const COMPANY_EVENT_CREATED = 'event.created.v1';

    public const COMPANY_EVENT_CANCELLED = 'event.cancelled.v1';

    public const CERTIFICATE_EXPIRING = 'certificate.expiring.v1';

    public const TRAINING_PLAN_UPDATED = 'training_plan.updated.v1';

    public const OFFBOARDING_STARTED = 'offboarding.started.v1';

    public const OFFBOARDING_CANCELLED = 'offboarding.cancelled.v1';

    // OFF-2 a OFF-5 · ME-09: proceso de salida (tareas, accesos, encuesta y cierre).
    public const OFFBOARDING_TASK_COMPLETED = 'offboarding.task_completed.v1';

    public const OFFBOARDING_ACCESS_REVOKED = 'offboarding.access_revoked.v1';

    public const OFFBOARDING_COMPLETED = 'offboarding.completed.v1';

    public const OFFBOARDING_EXIT_SURVEY_REQUESTED = 'offboarding.exit_survey_requested.v1';

    public const OFFBOARDING_ASSETS_PENDING = 'offboarding.assets_pending.v1';

    // HIS-2 · HIS-4: movimientos de personal (promoción y traslado para la analítica) y su trámite.
    public const EMPLOYEE_PROMOTED = 'employee.promoted.v1';

    public const EMPLOYEE_TRANSFERRED = 'employee.transferred.v1';

    public const PERSONNEL_ACTION_REQUESTED = 'personnel_action.requested.v1';

    public const PERSONNEL_ACTION_CANCELLED = 'personnel_action.cancelled.v1';

    public const EMPLOYMENT_RETROACTIVE_CHANGE = 'employment.retroactive_change.v1';

    // COL-4 · RN-COL-06: cambio de datos personales propuesto por el colaborador y su aprobación.
    public const PERSON_DATA_CHANGE_REQUESTED = 'person.data_change_requested.v1';

    public const PERSON_DATA_CHANGE_APPROVED = 'person.data_change_approved.v1';

    // COL-6 · COL-7 · COL-8: derechohabientes, previsión y salud, cuentas de pago.
    public const DEPENDENT_REACHED_MAJORITY = 'dependent.reached_majority.v1';

    public const PENSION_AFFILIATION_CHANGED = 'employment.pension_changed.v1';

    public const HEALTH_REGIME_CHANGED = 'employment.health_changed.v1';

    public const BANK_ACCOUNT_CHANGE_REQUESTED = 'bank_account.change_requested.v1';

    public const BANK_ACCOUNT_CHANGED = 'bank_account.changed.v1';

    // Asistencia / Vacaciones
    public const LEAVE_REQUESTED = 'leave.requested.v1';

    public const LEAVE_APPROVED = 'leave.approved.v1';

    public const LEAVE_REJECTED = 'leave.rejected.v1';

    public const LEAVE_CANCELLED = 'leave.cancelled.v1';

    // VAC-3 · Inicio y fin del goce de vacaciones aprobadas (la reserva pasa a «tomadas» al iniciar).
    public const LEAVE_STARTED = 'leave.started.v1';

    public const LEAVE_COMPLETED = 'leave.completed.v1';

    // VAC-2 · Libro de vacaciones: ajuste de saldo (RN-VAC-13), periodo ganado y periodo vencido (RN-VAC-09).
    public const LEAVE_BALANCE_ADJUSTED = 'leave.balance_adjusted.v1';

    public const LEAVE_PERIOD_EARNED = 'leave.period_earned.v1';

    public const LEAVE_PERIOD_EXPIRING = 'leave.period_expiring.v1';

    // TUR-1 · TUR-4 · TUR-6 · Horarios y turnos: horario asignado con vigencia, planificación publicada, turno
    // publicado cambiado o retirado (RN-TUR-05) e intercambio entre compañeros.
    public const SCHEDULE_ASSIGNED = 'schedule.assigned.v1';

    public const SHIFTS_PUBLISHED = 'shifts.published.v1';

    public const SHIFT_CHANGED = 'shift.changed.v1';

    public const SHIFT_SWAP_REQUESTED = 'shift.swap_requested.v1';

    public const SHIFT_SWAP_APPROVED = 'shift.swap_approved.v1';

    public const ATTENDANCE_PUNCHED = 'attendance.punched.v1';

    public const ATTENDANCE_PERIOD_CLOSED = 'attendance.period_closed.v1';

    public const ATTENDANCE_PERIOD_REOPENED = 'attendance.period_reopened.v1';

    public const ATTENDANCE_DAY_CALCULATED = 'attendance.day_calculated.v1';

    public const ATTENDANCE_ABSENCE_DETECTED = 'attendance.absence_detected.v1';

    public const ATTENDANCE_CORRECTION_REQUESTED = 'attendance.correction_requested.v1';

    public const ATTENDANCE_CORRECTION_APPROVED = 'attendance.correction_approved.v1';

    public const OVERTIME_REQUESTED = 'overtime.requested.v1';

    public const OVERTIME_DECIDED = 'overtime.decided.v1';

    // BHO-3 · BHO-4 · BHO-5 · Libro de la bolsa de horas.
    public const TIME_BANK_CREDITED = 'time_bank.credited.v1';

    public const TIME_BANK_USED = 'time_bank.used.v1';

    public const TIME_BANK_EXPIRED = 'time_bank.expired.v1';

    // TSH-2 · TSH-3 · Hojas de tiempo (ME-18).
    public const TIMESHEET_SUBMITTED = 'timesheet.submitted.v1';

    public const TIMESHEET_APPROVED = 'timesheet.approved.v1';

    public const TIMESHEET_RETURNED = 'timesheet.returned.v1';

    // Planilla / Nómina
    public const PAYROLL_CALCULATED = 'payroll.calculated.v1';

    // PER-1 · Periodo abierto, enviado, devuelto y reabierto.
    public const PAYROLL_PERIOD_OPENED = 'payroll.period_opened.v1';

    public const PAYROLL_SUBMITTED = 'payroll.submitted.v1';

    public const PAYROLL_RETURNED = 'payroll.returned.v1';

    public const PAYROLL_REOPENED = 'payroll.reopened.v1';

    public const PAYROLL_APPROVED = 'payroll.approved.v1';

    public const PAYROLL_CLOSED = 'payroll.closed.v1';

    // PER-10 · RN-PER-12 · Pago del periodo registrado (lotes confirmados).
    public const PAYROLL_PAID = 'payroll.paid.v1';

    // PRV-1 a PRV-3 · Provisiones mensuales y asientos contables de planilla.
    public const ACCOUNTING_PROVISION_POSTED = 'accounting.provision_posted.v1';

    public const ACCOUNTING_ENTRY_GENERATED = 'accounting.entry_generated.v1';

    public const ACCOUNTING_ENTRY_EXPORTED = 'accounting.entry_exported.v1';

    // LOC-1 a LOC-3 · Locadores: alta del prestador y recibos por honorarios registrados, aprobados y pagados.
    public const CONTRACTOR_CREATED = 'contractor.created.v1';

    public const FEE_RECEIPT_REGISTERED = 'fee_receipt.registered.v1';

    public const FEE_RECEIPT_APPROVED = 'fee_receipt.approved.v1';

    public const FEE_RECEIPT_PAID = 'fee_receipt.paid.v1';

    // PRE-1 a PRE-3 · ME-21 y ME-22: préstamos, adelantos y su descuento en planilla.
    public const LOAN_DISBURSED = 'loan.disbursed.v1';

    public const LOAN_INSTALLMENT_RESCHEDULED = 'loan.installment_rescheduled.v1';

    public const LOAN_PAID_OFF = 'loan.paid_off.v1';

    /** NOM-12 · Convocatoria de temporada agraria enviada a los extrabajadores con derecho preferencial. */
    public const AGRARIAN_SEASON_CALL_SENT = 'agrarian_season_call.sent.v1';

    public const ADVANCE_PAID = 'advance.paid.v1';

    public const ADVANCE_DEDUCTED = 'advance.deducted.v1';

    // ATS-1 · ATS-2 · ME-05: vacantes.
    public const REQUISITION_CREATED = 'requisition.created.v1';

    public const REQUISITION_APPROVED = 'requisition.approved.v1';

    public const REQUISITION_PUBLISHED = 'requisition.published.v1';

    public const REQUISITION_ON_HOLD = 'requisition.on_hold.v1';

    public const REQUISITION_CLOSED = 'requisition.closed.v1';

    /** ATS-2 · Publicación o retiro de una oferta en una bolsa externa: sale por el adaptador. */
    public const JOB_POSTING_SYNC_REQUESTED = 'job_posting.sync_requested.v1';

    // ENT-1 a ENT-6 · Entrevistas, evaluaciones y ofertas (ME-07).
    public const INTERVIEW_SCHEDULED = 'interview.scheduled.v1';

    public const INTERVIEW_RESCHEDULED = 'interview.rescheduled.v1';

    public const INTERVIEW_CANCELLED = 'interview.cancelled.v1';

    public const INTERVIEW_COMPLETED = 'interview.completed.v1';

    public const INTERVIEW_CANDIDATE_RESPONDED = 'interview.candidate_responded.v1';

    public const SCORECARD_SUBMITTED = 'scorecard.submitted.v1';

    public const OFFER_CREATED = 'offer.created.v1';

    public const OFFER_APPROVED = 'offer.approved.v1';

    public const OFFER_SENT = 'offer.sent.v1';

    public const OFFER_DECLINED = 'offer.declined.v1';

    public const OFFER_EXPIRED = 'offer.expired.v1';

    public const OFFER_WITHDRAWN = 'offer.withdrawn.v1';

    /** ENT-6 · Aviso de cierre a un candidato que no fue elegido (correo por el puerto). */
    public const APPLICATION_CLOSING_NOTICE = 'application.closing_notice.v1';

    // DES-1 a DES-6 · Evaluación de desempeño (ME-25 campaña, ME-26 evaluación individual).
    public const REVIEW_CYCLE_LAUNCHED = 'review_cycle.launched.v1';

    public const REVIEW_CYCLE_EVALUATION_CLOSED = 'review_cycle.evaluation_closed.v1';

    public const REVIEW_CYCLE_CANCELLED = 'review_cycle.cancelled.v1';

    public const REVIEW_CYCLE_CLOSED = 'review_cycle.closed.v1';

    public const REVIEW_ASSIGNED = 'review.assigned.v1';

    public const REVIEW_STARTED = 'review.started.v1';

    public const REVIEW_SUBMITTED = 'review.submitted.v1';

    public const REVIEW_REOPENED = 'review.reopened.v1';

    public const REVIEW_CALIBRATED = 'review.calibrated.v1';

    public const REVIEW_PUBLISHED = 'review.published.v1';

    // COM-2 · COM-4 · COM-6 · COM-7 · Compensaciones (M-COM §11).
    public const SALARY_BAND_CHANGED = 'salary_band.changed.v1';

    public const COMPENSATION_CYCLE_LAUNCHED = 'compensation_cycle.launched.v1';

    public const COMPENSATION_CYCLE_PROPOSALS_SUBMITTED = 'compensation_cycle.proposals_submitted.v1';

    public const COMPENSATION_CYCLE_APPROVED = 'compensation_cycle.approved.v1';

    public const COMPENSATION_CYCLE_APPLIED = 'compensation_cycle.applied.v1';

    public const COMPENSATION_CYCLE_CANCELLED = 'compensation_cycle.cancelled.v1';

    public const PAY_EQUITY_POLICY_PUBLISHED = 'pay_equity.policy_published.v1';

    public const PAY_EQUITY_COMMUNICATION_ACKNOWLEDGED = 'pay_equity.communication_acknowledged.v1';

    public const REVIEW_ACKNOWLEDGED = 'review.acknowledged.v1';

    public const REVIEW_CANCELLED = 'review.cancelled.v1';

    /** PRE-5 · Desembolso de un adelanto por billetera ordenado: el suscriptor llama al proveedor con idempotencia. */
    public const ADVANCE_PAYOUT_REQUESTED = 'advance.payout_requested.v1';

    /** PRE-5 · La billetera rechazó el pago: el adelanto se revierte (queda cancelado, sin descuento). */
    public const ADVANCE_PAYOUT_REJECTED = 'advance.payout_rejected.v1';

    // LIQ-1 a LIQ-4 · ME-23: liquidación de beneficios sociales al cese.
    public const SETTLEMENT_CALCULATED = 'settlement.calculated.v1';

    public const SETTLEMENT_APPROVED = 'settlement.approved.v1';

    public const SETTLEMENT_PAID = 'settlement.paid.v1';

    public const SETTLEMENT_DOCUMENTS_ISSUED = 'settlement.documents_issued.v1';

    public const SETTLEMENT_VOIDED = 'settlement.voided.v1';

    public const SETTLEMENT_PAYMENT_DUE = 'settlement.payment_due.v1';

    // DEC-2 a DEC-4 · ME-24 · Declaración o archivo oficial: generado, validado, presentado, aceptado, observado y rectificado.
    public const FILING_STATUS_CHANGED = 'filing.status_changed.v1';

    // DEC-3 · RN-DEC-04 · Novedad del T-Registro pendiente con su plazo.
    public const TREGISTRO_PENDING = 'tregistro.pending.v1';

    // DEC-9 · Declaración jurada de rentas de otros empleadores validada: la proyección de quinta la usa desde su mes.
    public const EXTERNAL_INCOME_VALIDATED = 'external_income.validated.v1';

    // DEC-11 · ME-49 · Devolución de un exceso de retención de quinta.
    public const FIFTH_REFUND_PAID = 'fifth_category.refund_paid.v1';

    public const FIFTH_REFUND_COMPENSATED = 'fifth_category.refund_compensated.v1';

    public const FIFTH_REFUND_REQUESTED = 'fifth_category.refund_requested.v1';

    public const FIFTH_REFUND_CLOSED = 'fifth_category.refund_closed.v1';

    // PER-7 · Anomalías detectadas al comparar el cálculo con el periodo anterior.
    public const PAYROLL_ANOMALY_DETECTED = 'payroll.anomaly_detected.v1';

    // NOM-8 · Corrida de cálculo en cola: la procesa el consumidor por relación, con avance y reanudación.
    public const PAYROLL_RUN_REQUESTED = 'payroll.run_requested.v1';

    public const PAYSLIP_PUBLISHED = 'payslip.published.v1';

    // Selección / Reclutamiento
    public const CANDIDATE_HIRED = 'candidate.hired.v1';

    // ATS-4 a ATS-8 · Postulaciones y fichas de candidato.
    public const CANDIDATE_APPLIED = 'candidate.applied.v1';

    public const APPLICATION_STAGE_CHANGED = 'application.stage_changed.v1';

    public const APPLICATION_REJECTED = 'application.rejected.v1';

    public const APPLICATION_WITHDRAWN = 'application.withdrawn.v1';

    public const CANDIDATE_ANONYMIZED = 'candidate.anonymized.v1';

    public const CANDIDATE_MESSAGE_REQUESTED = 'candidate.message_requested.v1';

    public const OFFER_ACCEPTED = 'offer.accepted.v1';

    // Documentos / Archivos
    public const DOCUMENT_UPLOADED = 'document.uploaded.v1';

    // DOC-1 · DOC-2 · ME-12: legajo digital (revisión, archivo y vencimientos, RN-DOC-09).
    public const DOCUMENT_APPROVED = 'document.approved.v1';

    public const DOCUMENT_REJECTED = 'document.rejected.v1';

    public const DOCUMENT_ARCHIVED = 'document.archived.v1';

    public const DOCUMENT_EXPIRING = 'document.expiring.v1';

    public const DOCUMENT_EXPIRED = 'document.expired.v1';

    // DOC-3 · DOC-5 · Solicitudes de documentos y documentos generados desde plantilla.
    public const DOCUMENT_REQUESTED = 'document.requested.v1';

    public const DOCUMENT_GENERATED = 'document.generated.v1';

    public const DOCUMENT_GENERATION_STARTED = 'document.generation_started.v1';

    // UI-11 · Exportación grande pedida: se genera en segundo plano y avisa cuando está lista.
    public const EXPORT_REQUESTED = 'export.requested.v1';

    // RPT-2 · RN-RPT-07 · Reporte que supera el límite de filas: se ejecuta en segundo plano y avisa con un enlace.
    public const REPORT_RUN_REQUESTED = 'report.run_requested.v1';

    public const SIGNATURE_COMPLETED = 'signature.completed.v1';

    // DOC-6 · Flujo de firma: envío (o recordatorio) al firmante de turno y rechazo con motivo.
    public const SIGNATURE_SENT = 'signature.sent.v1';

    public const SIGNATURE_DECLINED = 'signature.declined.v1';

    // Identidad
    public const USER_PASSWORD_RESET_REQUESTED = 'user.password_reset_requested.v1';

    public const USER_INVITED = 'user.invited.v1';

    /** SEG-2: código de ingreso o de activación por SMS/WhatsApp (cifrado, nunca en claro). */
    public const USER_MESSAGE_CODE_ISSUED = 'user.message_code_issued.v1';

    // Aprobaciones (WFL)
    public const APPROVAL_REQUESTED = 'approval.requested.v1';

    public const APPROVAL_STEP_APPROVED = 'approval.step_approved.v1';

    public const APPROVAL_APPROVED = 'approval.approved.v1';

    public const APPROVAL_REJECTED = 'approval.rejected.v1';

    public const APPROVAL_ESCALATED = 'approval.escalated.v1';

    public const APPROVAL_CANCELLED = 'approval.cancelled.v1';

    public const APPROVAL_REMINDER = 'approval.reminder.v1';

    public const APPROVAL_TASK_ASSIGNED = 'approval.task_assigned.v1';

    public const TASK_ASSIGNED = 'task.assigned.v1';

    // Notificaciones (NOT)
    public const NOTIFICATION_DELIVERY_REQUESTED = 'notification.delivery_requested.v1';

    /** NOT-5: mensaje directo por SMS/WhatsApp (variables cifradas: pueden llevar un código). */
    public const MESSAGE_SEND_REQUESTED = 'message.send_requested.v1';

    /** NOT-5: plantilla de WhatsApp enviada a aprobación del proveedor. */
    public const MESSAGE_TEMPLATE_APPROVAL_REQUESTED = 'message.template_approval_requested.v1';

    /** NOT-5: mensaje entrante de un colaborador por SMS/WhatsApp (lo consume M-WHA). */
    public const MESSAGE_RECEIVED = 'message.received.v1';

    /** WHA-2: respuesta de la conversación de autoservicio por WhatsApp, lista para enviarse por el proveedor. */
    public const WHATSAPP_REPLY_REQUESTED = 'whatsapp.reply_requested.v1';

    /** WHA-1: un número de WhatsApp quedó vinculado a una persona tras verificar documento y código. */
    public const WHATSAPP_LINKED = 'whatsapp.linked.v1';

    /** WHA-1: un número de WhatsApp se desvinculó (portal, RRHH o cese, RN-WHA-06). */
    public const WHATSAPP_UNLINKED = 'whatsapp.unlinked.v1';

    /** WHA-2: la conversación se derivó a RRHH (consulta no entendida o sensible, RN-WHA-07). */
    public const WHATSAPP_HANDOFF_REQUESTED = 'whatsapp.handoff_requested.v1';

    /** NOT-3: verificar en el proveedor el remitente de correo propio de la organización. */
    public const EMAIL_SENDER_VERIFICATION_REQUESTED = 'message_channel.sender_verification_requested.v1';

    /** NOT-3: una dirección de correo rebotó (o se quejó) y quedó marcada como inválida. */
    public const EMAIL_ADDRESS_BOUNCED = 'user_identity.email_bounced.v1';

    public const TASK_OVERDUE = 'task.overdue.v1';

    // Auditoría (AUD-5)
    public const AUDIT_INTEGRITY_FAILED = 'audit.integrity_failed.v1';

    // Importaciones (IMP-1)
    public const IMPORT_VALIDATED = 'import.validated.v1';

    public const IMPORT_STARTED = 'import.started.v1';

    public const IMPORT_COMPLETED = 'import.completed.v1';

    public const IMPORT_FAILED = 'import.failed.v1';

    public const IMPORT_REVERTED = 'import.reverted.v1';

    // Puesta en marcha (IMP-3, IMP-4)
    public const COUNTRY_PACK_APPLIED = 'country_pack.applied.v1';

    // PAI-1 · Paquete de país activado para una empresa
    public const COUNTRY_PACK_ACTIVATED = 'country_pack.activated.v1';

    // Modo estudio contable (EST-2, EST-3)
    public const PARTNER_CLIENT_LINKED = 'partner.client_linked.v1';

    public const PARTNER_DELEGATION_REVOKED = 'partner.delegation_revoked.v1';

    public const PARTNER_BATCH_EXECUTED = 'partner.batch_executed.v1';

    public const ONBOARDING_SETUP_COMPLETED = 'onboarding_setup.completed.v1';

    // ONB-1 a ONB-4 · Pre-ingreso y onboarding (ME-08).
    public const PREBOARDING_INVITED = 'preboarding.invited.v1';

    public const PREBOARDING_CODE_REQUESTED = 'preboarding.code_requested.v1';

    public const PREBOARDING_SUBMITTED = 'preboarding.submitted.v1';

    public const PREBOARDING_OBSERVED = 'preboarding.observed.v1';

    public const PREBOARDING_COMPLETED = 'preboarding.completed.v1';

    public const ONBOARDING_STARTED = 'onboarding.started.v1';

    public const ONBOARDING_TASK_ASSIGNED = 'onboarding.task_assigned.v1';

    public const ONBOARDING_TASK_COMPLETED = 'onboarding.task_completed.v1';

    public const ONBOARDING_PAUSED = 'onboarding.paused.v1';

    public const ONBOARDING_RESUMED = 'onboarding.resumed.v1';

    public const ONBOARDING_COMPLETED = 'onboarding.completed.v1';

    public const ONBOARDING_CANCELLED = 'onboarding.cancelled.v1';

    public const ONBOARDING_CHECKPOINT_HELD = 'onboarding.checkpoint_held.v1';

    public const ONBOARDING_TASK_OVERDUE = 'onboarding.task_overdue.v1';

    public const ONBOARDING_TASK_ESCALATED = 'onboarding.task_escalated.v1';

    public const PROBATION_REVIEW_REQUESTED = 'onboarding.probation_review_requested.v1';

    public const PROBATION_REVIEW_SUBMITTED = 'onboarding.probation_review_submitted.v1';

    public const PROBATION_DECIDED = 'onboarding.probation_decided.v1';

    // FBK-1 · FBK-2 · FBK-3 · Reuniones 1:1 y feedback continuo.
    public const ONE_ON_ONE_HELD = 'one_on_one.held.v1';

    public const ONE_ON_ONE_COMMITMENT_CREATED = 'one_on_one.commitment_created.v1';

    public const FEEDBACK_REQUESTED = 'feedback.requested.v1';

    public const FEEDBACK_GIVEN = 'feedback.given.v1';

    // BNF-3 · BNF-5 · Beneficios: inscripción activa, fin y cambio de elegibilidad (la planilla deja de generar el cargo).
    public const BENEFIT_ENROLLED = 'benefit.enrolled.v1';

    public const BENEFIT_ENDED = 'benefit.ended.v1';

    public const BENEFIT_ELIGIBILITY_CHANGED = 'benefit.eligibility_changed.v1';

    // SST-1 a SST-11 · Seguridad y salud en el trabajo.
    public const SST_INCIDENT_REPORTED = 'sst.incident_reported.v1';

    public const SST_INCIDENT_CLASSIFIED = 'sst.incident_classified.v1';

    public const SST_INVESTIGATION_STARTED = 'sst.investigation_started.v1';

    public const SST_INCIDENT_CLOSED = 'sst.incident_closed.v1';

    public const SST_CORRECTIVE_ACTION_CREATED = 'sst.corrective_action_created.v1';

    public const SST_CORRECTIVE_ACTION_EXECUTED = 'sst.corrective_action_executed.v1';

    public const SST_CORRECTIVE_ACTION_VERIFIED = 'sst.corrective_action_verified.v1';

    public const SST_CORRECTIVE_ACTION_OVERDUE = 'sst.corrective_action_overdue.v1';

    public const SST_INSPECTION_COMPLETED = 'sst.inspection_completed.v1';

    public const SST_EXAM_EXPIRING = 'sst.exam_expiring.v1';

    public const SST_MINUTES_SIGNED = 'sst.minutes_signed.v1';

    public const SST_ELECTION_STAGE_CHANGED = 'sst.election_stage_changed.v1';

    public const SST_COMMITTEE_INSTALLED = 'sst.committee_installed.v1';

    // CUM-2 · CUM-6 · CUM-7 · Cumplimiento laboral: cambio de semáforo de una obligación, obligación incumplida,
    // expediente de inspección generado y requerimientos de la autoridad (registro y plazo por vencer).
    public const COMPLIANCE_STATUS_CHANGED = 'compliance.status_changed.v1';

    public const COMPLIANCE_OBLIGATION_OVERDUE = 'compliance.obligation_overdue.v1';

    public const INSPECTION_FILE_REQUESTED = 'inspection_file.requested.v1';

    public const INSPECTION_FILE_GENERATED = 'inspection_file.generated.v1';

    public const AUTHORITY_REQUEST_REGISTERED = 'authority_request.registered.v1';

    public const AUTHORITY_REQUEST_DUE = 'authority_request.due.v1';

    // SIN-1 · SIN-4 · Relaciones sindicales: afiliación (sin identidad del sindicato fuera del módulo) y convenios.
    public const UNION_MEMBERSHIP_STARTED = 'union.membership_started.v1';

    public const UNION_MEMBERSHIP_ENDED = 'union.membership_ended.v1';

    public const PRIVACY_CONSENT_GRANTED = 'privacy.consent_granted.v1';

    public const PRIVACY_CONSENT_REVOKED = 'privacy.consent_revoked.v1';

    public const PRIVACY_REQUEST_RECEIVED = 'privacy.request_received.v1';

    public const PRIVACY_REQUEST_RESOLVED = 'privacy.request_resolved.v1';

    public const PRIVACY_INCIDENT_OPENED = 'privacy.incident_opened.v1';

    public const PRIVACY_RETENTION_BATCH_EXECUTED = 'privacy.retention_batch_executed.v1';

    public const BRANDING_UPDATED = 'branding.updated.v1';

    /** INT-1 · Integración instalada por la organización. */
    public const INTEGRATION_INSTALLED = 'integration.installed.v1';

    /** INT-1 · Sincronización pedida (a mano o por programación): la ejecuta el suscriptor del marco de integraciones. */
    public const INTEGRATION_SYNC_REQUESTED = 'integration.sync_requested.v1';

    /** INT-1 · Sincronización terminada con su resultado. */
    public const INTEGRATION_SYNC_COMPLETED = 'integration.sync_completed.v1';

    /** INT-1 · RN-INT-06 · Cambió la salud de una integración (p. ej. se pausó por fallos seguidos). */
    public const INTEGRATION_HEALTH_CHANGED = 'integration.health_changed.v1';

    /** INT-3 · Envío de un lote de pago aprobado por la segunda persona: sale al banco por la conexión directa. */
    public const PAYMENT_BATCH_TRANSMISSION_APPROVED = 'payment_batch.transmission_approved.v1';

    /** INT-7 · Evaluación externa o verificación de antecedentes pedida para un candidato. */
    public const EXTERNAL_ASSESSMENT_REQUESTED = 'external_assessment.requested.v1';

    public const DOMAIN_VERIFIED = 'domain.verified.v1';

    public const COLLECTIVE_AGREEMENT_REGISTERED = 'collective_agreement.registered.v1';

    public const COLLECTIVE_AGREEMENT_CLAUSE_ADDED = 'collective_agreement.clause_added.v1';

    public const COLLECTIVE_AGREEMENT_EXPIRING = 'collective_agreement.expiring.v1';

    // REC-2 · REC-3 · Reconocimientos dados y ocultados por moderación.
    public const RECOGNITION_GIVEN = 'recognition.given.v1';

    public const RECOGNITION_HIDDEN = 'recognition.hidden.v1';

    // ACT-1 a ACT-6 · Activos, EPP y uniformes; GAS-1 a GAS-6 · Gastos y viáticos; lote de pago confirmado (GAS-6).
    public const ASSET_CREATED = 'asset.created.v1';

    public const ASSET_ASSIGNED = 'asset.assigned.v1';

    public const ASSET_RETURNED = 'asset.returned.v1';

    public const ASSET_SENT_TO_MAINTENANCE = 'asset.sent_to_maintenance.v1';

    public const ASSET_AVAILABLE = 'asset.available.v1';

    public const ASSET_LOST = 'asset.lost.v1';

    public const ASSET_RETIRED = 'asset.retired.v1';

    public const PPE_DELIVERED = 'ppe.delivered.v1';

    public const PPE_EXPIRING = 'ppe.expiring.v1';

    public const EXPENSE_SUBMITTED = 'expense.submitted.v1';

    public const EXPENSE_OBSERVED = 'expense.observed.v1';

    public const EXPENSE_APPROVED = 'expense.approved.v1';

    public const EXPENSE_REJECTED = 'expense.rejected.v1';

    public const EXPENSE_APPROVED_FOR_PAYROLL = 'expense.approved_for_payroll.v1';

    public const EXPENSE_PAID = 'expense.paid.v1';

    public const TRAVEL_ADVANCE_GRANTED = 'travel_advance.granted.v1';

    public const TRAVEL_ADVANCE_OVERDUE = 'travel_advance.overdue.v1';

    public const TRAVEL_ADVANCE_SETTLED = 'travel_advance.settled.v1';

    public const TRAVEL_ADVANCE_CLOSED = 'travel_advance.closed.v1';

    public const PAYMENT_BATCH_CONFIRMED = 'payment_batch.confirmed.v1';

    // Organización
    public const COMPANY_CREATED = 'company.created.v1';

    public const COMPANY_ARCHIVED = 'company.archived.v1';

    // Catálogo de puestos (ORG-5).
    public const JOB_PROFILE_CREATED = 'job_profile.created.v1';

    public const JOB_PROFILE_UPDATED = 'job_profile.updated.v1';

    // Posiciones (POS-1 · POS-2 · ME-03).
    public const POSITION_APPROVED = 'position.approved.v1';

    public const POSITION_OPENED = 'position.opened.v1';

    public const POSITION_FILLED = 'position.filled.v1';

    public const POSITION_VACATED = 'position.vacated.v1';

    public const POSITION_FROZEN = 'position.frozen.v1';

    public const POSITION_UNFROZEN = 'position.unfrozen.v1';

    public const POSITION_CLOSED = 'position.closed.v1';

    // Solicitudes de posición (POS-3 · ME-04).
    public const POSITION_REQUESTED = 'position.requested.v1';

    public const POSITION_REQUEST_APPROVED = 'position_request.approved.v1';

    public const POSITION_REQUEST_REJECTED = 'position_request.rejected.v1';

    public const POSITION_REQUEST_CANCELLED = 'position_request.cancelled.v1';

    // Ausencias y permisos (AUS-2 · ME-16).
    public const ABSENCE_REQUESTED = 'absence.requested.v1';

    public const ABSENCE_APPROVED = 'absence.approved.v1';

    public const ABSENCE_REJECTED = 'absence.rejected.v1';

    public const ABSENCE_CANCELLED = 'absence.cancelled.v1';

    public const ABSENCE_STARTED = 'absence.started.v1';

    public const ABSENCE_ENDED = 'absence.ended.v1';

    // AUS-3: un descanso aprobado pasó a subsidio (expediente de reembolso abierto).
    public const ABSENCE_SUBSIDY_STARTED = 'absence.subsidy_started.v1';

    // Organización (SAS-2): cambios de estado decididos desde la consola.
    public const TENANT_STATUS_CHANGED = 'tenant.status_changed.v1';

    // Módulos de la organización (SAS-5).
    public const TENANT_MODULE_CHANGED = 'tenant.module_changed.v1';

    // Unidades organizativas (ORG-3)
    public const ORG_UNIT_CREATED = 'org_unit.created.v1';

    public const ORG_UNIT_MOVED = 'org_unit.moved.v1';

    public const ORG_UNIT_MANAGER_CHANGED = 'org_unit.manager_changed.v1';

    public const ORG_UNIT_ARCHIVED = 'org_unit.archived.v1';

    // Suscripción de la organización (SAS-4): plan, complementos o estado.
    public const SUBSCRIPTION_CHANGED = 'subscription.changed.v1';

    // Cobro de la suscripción (SAS-11): envío del comprobante electrónico al proveedor y avisos del estado de cuenta.
    public const SAAS_INVOICE_ISSUE_REQUESTED = 'saas_invoice.issue_requested.v1';

    public const SAAS_BILLING_NOTICE = 'saas_billing.notice.v1';

    // Actualización normativa publicada desde la consola (PAR-4, RN-PAR-06): un evento por organización del país.
    public const LEGAL_PARAMETERS_PUBLISHED = 'legal_parameters.published.v1';

    // Límites y consumo (SAS-6): el consumo se acercó al tope del plan o llegó a él (RN-SAS-02, RN-SAS-03).
    public const LIMIT_WARNING = 'limit.warning.v1';

    public const LIMIT_REACHED = 'limit.reached.v1';

    public const USER_ACTIVATED = 'user.activated.v1';

    public const USER_SUSPENDED = 'user.suspended.v1';

    /** ALE-1 · Alerta levantada por el motor (una por causa; RN-ALE-05). */
    public const ALERT_RAISED = 'alert.raised.v1';

    /** ALE-1 · Alerta resuelta (por una persona o porque su causa desapareció; RN-ALE-03). */
    public const ALERT_RESOLVED = 'alert.resolved.v1';

    /** ALE-3 · Alerta descartada con motivo. */
    public const ALERT_DISMISSED = 'alert.dismissed.v1';

    // API-1 · API-4 · Credenciales de API y entregas de webhook agotadas (M-API §11).
    public const API_CREDENTIAL_CREATED = 'api.credential_created.v1';

    public const API_CREDENTIAL_REVOKED = 'api.credential_revoked.v1';

    public const WEBHOOK_DELIVERY_FAILED = 'webhook.delivery_failed.v1';

    /**
     * Catálogo de esquemas de payload versionados por tipo de evento.
     *
     * @var array<string, array{version: int, required_fields: array<int, string>, description: string}>
     */
    private static array $catalog = [
        self::EMPLOYEE_HIRED => [
            'version' => 1,
            'required_fields' => ['employee_id', 'first_name', 'last_name', 'hire_date'],
            'description' => 'Colaborador contratado en la organización',
        ],
        self::EMPLOYEE_UPDATED => [
            'version' => 1,
            'required_fields' => ['employee_id', 'updated_fields'],
            'description' => 'Datos de colaborador actualizados',
        ],
        self::EMPLOYEE_TERMINATED => [
            'version' => 1,
            'required_fields' => ['employee_id', 'termination_date', 'reason'],
            'description' => 'Cese registrado de colaborador',
        ],
        self::PERSON_DATA_CHANGE_REQUESTED => [
            'version' => 1,
            'required_fields' => ['request_id', 'person_id', 'fields'],
            'description' => 'El colaborador propuso cambios de datos personales que esperan a RRHH',
        ],
        self::PERSON_DATA_CHANGE_APPROVED => [
            'version' => 1,
            'required_fields' => ['request_id', 'person_id', 'fields'],
            'description' => 'RRHH aprobó y aplicó cambios de datos personales propuestos por el colaborador',
        ],
        self::EMPLOYMENT_ACTIVATED => [
            'version' => 1,
            'required_fields' => ['employment_id', 'person_id', 'legal_entity_id', 'hire_date'],
            'description' => 'Relación laboral activa: empieza a marcar, a generar saldos y a entrar en planilla (ME-01)',
        ],
        self::DEPENDENT_REACHED_MAJORITY => [
            'version' => 1,
            'required_fields' => ['dependent_id', 'person_id', 'reached_on'],
            'description' => 'Un hijo derechohabiente cumplió la mayoría de edad: RRHH revisa si sigue como derechohabiente (COL-6)',
        ],
        self::PENSION_AFFILIATION_CHANGED => [
            'version' => 1,
            'required_fields' => ['employment_id', 'pension_system', 'effective_from'],
            'description' => 'Cambio de sistema, administradora o tipo de comisión con fecha efectiva; fuente de los aportes (COL-7)',
        ],
        self::HEALTH_REGIME_CHANGED => [
            'version' => 1,
            'required_fields' => ['employment_id', 'health_scheme', 'effective_from'],
            'description' => 'Cambio del régimen de salud (EsSalud, EPS con plan) con fecha efectiva (COL-7)',
        ],
        self::BANK_ACCOUNT_CHANGE_REQUESTED => [
            'version' => 1,
            'required_fields' => ['bank_account_id', 'employment_id', 'person_id', 'purpose'],
            'description' => 'Se registró una cuenta de pago nueva o cambiada que espera aprobación; se avisa al titular (RN-COL-11)',
        ],
        self::BANK_ACCOUNT_CHANGED => [
            'version' => 1,
            'required_fields' => ['bank_account_id', 'employment_id', 'person_id', 'purpose', 'effective_from'],
            'description' => 'La cuenta de pago cambió y rige desde la fecha; se avisa al titular por un canal distinto (RN-COL-11)',
        ],
        self::EMPLOYEE_HIRE_CANCELLED => [
            'version' => 1,
            'required_fields' => ['employment_id', 'person_id', 'legal_entity_id'],
            'description' => 'Ingreso anulado antes de empezar: libera la posición y cancela el onboarding (ME-01)',
        ],
        self::EMPLOYEE_REHIRED => [
            'version' => 1,
            'required_fields' => ['employment_id', 'person_id', 'legal_entity_id', 'hire_date', 'rehire_of_employment_id'],
            'description' => 'Reingreso: relación nueva de una persona con una relación anterior cesada, que queda intacta (COL-10)',
        ],
        self::CONTRACT_CREATED => ['version' => 1, 'required_fields' => ['contract_id', 'employment_id'], 'description' => 'Contrato enviado a aprobación o a firma (ME-11)'],
        self::CONTRACT_ISSUED => ['version' => 1, 'required_fields' => ['contract_id', 'employment_id', 'document_id'], 'description' => 'Contrato aprobado: documento generado y listo para firmar (ME-11)'],
        self::CONTRACT_SIGNED => ['version' => 1, 'required_fields' => ['contract_id', 'employment_id', 'signature_origin'], 'description' => 'Contrato firmado por ambas partes (RN-CON-06)'],
        self::CONTRACT_STARTED => ['version' => 1, 'required_fields' => ['contract_id', 'employment_id', 'starts_on'], 'description' => 'Contrato vigente desde su fecha de inicio (ME-11)'],
        self::CONTRACT_RENEWED => ['version' => 1, 'required_fields' => ['contract_id', 'renewal_of_contract_id', 'employment_id'], 'description' => 'Renovación firmada que sucede al contrato anterior (CON-3)'],
        self::CONTRACT_AMENDED => ['version' => 1, 'required_fields' => ['contract_id', 'addendum_id', 'kind', 'effective_on'], 'description' => 'Adenda firmada; aplica sus cambios con vigencia (RN-CON-08)'],
        self::CONTRACT_EXPIRED => ['version' => 1, 'required_fields' => ['contract_id', 'employment_id', 'ends_on'], 'description' => 'Contrato a plazo vencido sin renovación ni cese: riesgo de desnaturalización (RN-CON-05)'],
        self::CONTRACT_TERMINATED => ['version' => 1, 'required_fields' => ['contract_id', 'employment_id', 'reason'], 'description' => 'Contrato terminado (cese, renovación o término registrado)'],
        self::CONTRACT_VOIDED => ['version' => 1, 'required_fields' => ['contract_id', 'employment_id'], 'description' => 'Contrato anulado antes de empezar a regir'],
        self::CONTRACT_PROBATION_ENDING => ['version' => 1, 'required_fields' => ['contract_id', 'employment_id', 'trial_period_ends_on'], 'description' => 'El periodo de prueba termina pronto: aviso al jefe y a RRHH (CON-2)'],
        self::CONTRACT_EXPIRING => ['version' => 1, 'required_fields' => ['contract_id', 'employment_id', 'ends_on', 'days_left'], 'description' => 'Un contrato vence dentro de la anticipación configurada: aviso al jefe y a RRHH con el acumulado (RN-CON-04)'],
        self::CONTRACT_CAP_APPROACHING => ['version' => 1, 'required_fields' => ['contract_id', 'employment_id', 'explanation'], 'description' => 'El tiempo acumulado a modalidad se acerca al tope: renovar podría desnaturalizar el contrato (RN-CON-02/03)'],
        self::TEAM_KEY_DATE_UPCOMING => ['version' => 1, 'required_fields' => ['employment_id', 'kind', 'date'], 'description' => 'Se acerca el cumpleaños o el aniversario de ingreso de un integrante del equipo (MSS-4)'],
        self::TICKET_SLA_BREACHED => ['version' => 1, 'required_fields' => ['ticket_id', 'kind', 'queue_id'], 'description' => 'Una solicitud a RRHH venció su plazo de primera respuesta o de resolución (HSD-3 · RN-HSD-04); kind first_response|resolution'],
        self::TICKET_CLOSED => ['version' => 1, 'required_fields' => ['ticket_id', 'reason'], 'description' => 'Solicitud a RRHH cerrada por el solicitante, por RRHH o automáticamente (HSD-2 · RN-HSD-03/06); se pide la valoración'],
        self::TICKET_RATED => ['version' => 1, 'required_fields' => ['ticket_id', 'rating'], 'description' => 'El solicitante valoró la atención de su solicitud cerrada (HSD-7)'],
        self::DEVELOPMENT_PLAN_CREATED => ['version' => 1, 'required_fields' => ['development_plan_id', 'employment_id', 'origin'], 'description' => 'Plan de desarrollo creado, desde brechas o a mano (CAR-1)'],
        self::DEVELOPMENT_PLAN_ACTION_ADDED => ['version' => 1, 'required_fields' => ['development_plan_id', 'action_id', 'action_kind'], 'description' => 'Acción agregada a un plan de desarrollo; si es un curso, con su inscripción (CAR-1 · RN-CAR-04)'],
        self::DEVELOPMENT_PLAN_COMPLETED => ['version' => 1, 'required_fields' => ['development_plan_id', 'employment_id', 'progress_pct'], 'description' => 'Plan de desarrollo cerrado con lo alcanzado (CAR-1)'],
        self::SUCCESSION_UPDATED => ['version' => 1, 'required_fields' => ['succession_plan_id', 'position_id', 'change'], 'description' => 'Cambió un plan de sucesión: posición crítica, sucesor, preparación, comunicación o «por revisar» (CAR-4 · RN-CAR-09); sin datos de las personas'],
        self::TALENT_REVIEW_CLOSED => ['version' => 1, 'required_fields' => ['talent_review_id', 'agreements'], 'description' => 'Sesión de revisión de talento cerrada con su foto y sus acuerdos (CAR-7); no dispara cambios sobre las personas (RN-CAR-01)'],
        self::SURVEY_SCHEDULED => ['version' => 1, 'required_fields' => ['survey_id', 'opens_at'], 'description' => 'Encuesta programada para abrirse en una fecha (ME-30)'],
        self::SURVEY_LAUNCHED => ['version' => 1, 'required_fields' => ['survey_id', 'kind', 'is_anonymous', 'invited'], 'description' => 'Encuesta abierta: población fijada e invitaciones enviadas (ENC-3)'],
        self::SURVEY_RESPONSE_SUBMITTED => ['version' => 1, 'required_fields' => ['survey_id', 'is_anonymous'], 'description' => 'Se recibió una respuesta; si la encuesta es anónima no lleva persona, respuesta ni hora útil para cruzarlas (RN-ENC-01)'],
        self::GRIEVANCE_AUTHORITY_COMMUNICATION_PREPARED => ['version' => 1, 'required_fields' => ['communication_id', 'kind', 'legal_entity_id'], 'description' => 'Comunicación a la autoridad de trabajo pendiente, con su vencimiento (DEN-8)'],
        self::GRIEVANCE_AUTHORITY_COMMUNICATION_FILED => ['version' => 1, 'required_fields' => ['communication_id', 'kind', 'sent_on'], 'description' => 'Comunicación a la autoridad presentada con su cargo (DEN-8)'],
        self::DISCIPLINARY_MEASURE_NOTIFIED => ['version' => 1, 'required_fields' => ['case_id', 'employment_id', 'kind', 'effective_on'], 'description' => 'Medida disciplinaria notificada (DIS-3)'],
        self::DISCIPLINARY_DISMISSAL_DECIDED => ['version' => 1, 'required_fields' => ['case_id', 'employment_id', 'effective_on'], 'description' => 'Despido disciplinario notificado; la salida se inicia con ese motivo (RN-DIS-06)'],
        self::SURVEY_CLOSED => ['version' => 1, 'required_fields' => ['survey_id', 'invited', 'responses'], 'description' => 'Encuesta cerrada; los resultados se calculan con el umbral de anonimato (ENC-4)'],
        self::SURVEY_RESULTS_PUBLISHED => ['version' => 1, 'required_fields' => ['survey_id', 'participation_pct'], 'description' => 'Resultados publicados a los jefes en su alcance (ME-30)'],
        self::SURVEY_ARCHIVED => ['version' => 1, 'required_fields' => ['survey_id'], 'description' => 'Encuesta archivada; se conservan sus agregados'],
        self::SURVEY_INVITATION_SENT => ['version' => 1, 'required_fields' => ['survey_id', 'employment_id', 'reason'], 'description' => 'Invitación automática a una encuesta por un evento del ciclo de vida (ENC-8)'],
        self::ACTION_PLAN_CREATED => ['version' => 1, 'required_fields' => ['action_plan_id', 'survey_id', 'dimension'], 'description' => 'Plan de acción creado desde los resultados de una encuesta (ENC-7)'],
        self::ACTION_PLAN_COMPLETED => ['version' => 1, 'required_fields' => ['action_plan_id', 'survey_id'], 'description' => 'Plan de acción completado (ENC-7)'],
        self::ACTION_PLAN_OVERDUE => ['version' => 1, 'required_fields' => ['action_plan_id', 'due_on'], 'description' => 'Plan de acción vencido sin avance; se alerta a su responsable y a RRHH (RN-ENC-10)'],
        self::OBJECTIVE_CREATED => ['version' => 1, 'required_fields' => ['goal_id', 'level', 'status'], 'description' => 'Un objetivo se envió (a aprobación o activo directo) o volvió a aprobación por un cambio de meta (OKR-1 · ME-27)'],
        self::OBJECTIVE_APPROVED => ['version' => 1, 'required_fields' => ['goal_id', 'approved_by_user_id'], 'description' => 'El jefe o RRHH aprobó un objetivo (ME-27)'],
        self::OBJECTIVE_UPDATED => ['version' => 1, 'required_fields' => ['goal_id', 'progress_pct'], 'description' => 'Se registró avance en un objetivo; el avance se recalculó desde sus resultados clave (OKR-2 · RN-OKR-01)'],
        self::OBJECTIVE_AT_RISK => ['version' => 1, 'required_fields' => ['goal_id', 'reason'], 'description' => 'Un objetivo quedó en riesgo (por su dueño o por confianza baja): se avisa al jefe (ME-27)'],
        self::OBJECTIVE_CLOSED => ['version' => 1, 'required_fields' => ['goal_id', 'final_score'], 'description' => 'Un objetivo se cerró con su calificación final; es insumo para el desempeño (ME-27)'],
        self::OBJECTIVE_CANCELLED => ['version' => 1, 'required_fields' => ['goal_id', 'reason'], 'description' => 'Un objetivo se canceló con motivo (ME-27)'],
        self::OBJECTIVE_STALE => ['version' => 1, 'required_fields' => ['goal_id', 'owner_employment_id', 'days'], 'description' => 'Un objetivo activo pasó su frecuencia de actualización sin avance: se recuerda al dueño (RN-OKR-06)'],
        self::COMPETENCY_LEVEL_RECORDED => ['version' => 1, 'required_fields' => ['employment_id', 'competency_id', 'level', 'source'], 'description' => 'Se registró el nivel observado de una competencia de una persona con su fuente; actualiza sus brechas (CMP-4 · RN-CMP-02)'],
        self::JOB_PROFILE_REQUIREMENTS_CHANGED => ['version' => 1, 'required_fields' => ['job_profile_id', 'version'], 'description' => 'Cambió el perfil de competencias de un puesto: nueva versión (CMP-2)'],
        self::SKILL_DECLARED => ['version' => 1, 'required_fields' => ['employment_skill_id', 'employment_id', 'skill_id'], 'description' => 'Un colaborador declaró una habilidad: queda declarada hasta que su jefe la valide (CMP-3 · RN-CMP-04)'],
        self::SKILL_VALIDATED => ['version' => 1, 'required_fields' => ['employment_skill_id', 'employment_id', 'skill_id', 'level'], 'description' => 'El jefe validó una habilidad con su nivel (CMP-3)'],
        self::SKILL_CERTIFICATION_EXPIRING => ['version' => 1, 'required_fields' => ['employment_skill_id', 'employment_id', 'expires_on'], 'description' => 'Una certificación registrada vence dentro del aviso o la validación de una habilidad pasó su vigencia (CMP-3 · RN-CMP-06)'],
        self::COURSE_PUBLISHED => ['version' => 1, 'required_fields' => ['course_id', 'content_version'], 'description' => 'Se publicó un curso o una nueva versión de su contenido (LMS-1, RN-LMS-05)'],
        self::COURSE_ASSIGNED => ['version' => 1, 'required_fields' => ['enrollment_id', 'course_id', 'employment_id'], 'description' => 'Se inscribió a una persona en un curso, a mano o por regla (LMS-5, RN-LMS-04)'],
        self::ENROLLMENT_STARTED => ['version' => 1, 'required_fields' => ['enrollment_id', 'course_id', 'employment_id'], 'description' => 'La persona inició el curso; queda fijada la versión cursada (ME-28, RN-LMS-05)'],
        self::COURSE_COMPLETED => ['version' => 1, 'required_fields' => ['enrollment_id', 'course_id', 'employment_id', 'compliance_tag'], 'description' => 'Curso completado (lecciones y evaluación, o asistencia); los cursos legales alimentan su registro obligatorio (ME-28, RN-LMS-06)'],
        self::COURSE_EXPIRED => ['version' => 1, 'required_fields' => ['enrollment_id', 'course_id', 'employment_id', 'due_on'], 'description' => 'Inscripción vencida por fecha límite superada (ME-28, RN-LMS-02)'],
        self::ENROLLMENT_CANCELLED => ['version' => 1, 'required_fields' => ['enrollment_id', 'course_id', 'employment_id'], 'description' => 'Inscripción cancelada a mano o por cese (ME-28, RN-LMS-07)'],
        self::CERTIFICATE_ISSUED => ['version' => 1, 'required_fields' => ['certificate_id', 'employment_id', 'verification_code'], 'description' => 'Certificado emitido o externo registrado, con código de verificación (LMS-4, RN-LMS-09)'],
        self::ANNOUNCEMENT_PUBLISHED => ['version' => 1, 'required_fields' => ['post_id', 'kind', 'version', 'requires_read_confirmation', 'audience_size'], 'description' => 'Publicación de comunicación interna publicada (al aprobarse, al publicarse o al llegar su fecha); se avisa a su segmento (CIN-1, CIN-2)'],
        self::ANNOUNCEMENT_READ => ['version' => 1, 'required_fields' => ['post_id', 'user_id'], 'description' => 'Un destinatario leyó la publicación (CIN-3)'],
        self::ANNOUNCEMENT_ACKNOWLEDGED => ['version' => 1, 'required_fields' => ['post_id', 'user_id', 'via'], 'description' => 'Un destinatario confirmó la lectura de un comunicado obligatorio; guarda fecha y medio (RN-CIN-02)'],
        self::POLICY_PUBLISHED => ['version' => 1, 'required_fields' => ['post_id', 'version'], 'description' => 'Se publicó una política o reglamento con lectura obligatoria (CIN-3)'],
        self::COMPANY_EVENT_CREATED => ['version' => 1, 'required_fields' => ['calendar_event_id', 'post_id', 'starts_at'], 'description' => 'Se publicó un evento de RRHH; aparece en el calendario de RRHH (CIN-4)'],
        self::COMPANY_EVENT_CANCELLED => ['version' => 1, 'required_fields' => ['calendar_event_id', 'reason'], 'description' => 'Se canceló un evento de RRHH; se avisa a los inscritos (CIN-4)'],
        self::CERTIFICATE_EXPIRING => ['version' => 1, 'required_fields' => ['certificate_id', 'employment_id', 'expires_on'], 'description' => 'Certificado por vencer: aviso y recertificación (LMS-4, RN-LMS-03)'],
        self::TRAINING_PLAN_UPDATED => ['version' => 1, 'required_fields' => ['training_plan_id', 'status'], 'description' => 'Cambió el estado del plan anual de capacitación (LMS-7)'],
        self::OFFBOARDING_STARTED => [
            'version' => 1,
            'required_fields' => ['employment_id', 'termination_id', 'termination_date', 'reason'],
            'description' => 'Cese registrado: la relación pasa a «En proceso de cese»; inicia el offboarding y la liquidación (ME-01)',
        ],
        self::OFFBOARDING_CANCELLED => [
            'version' => 1,
            'required_fields' => ['employment_id', 'termination_id'],
            'description' => 'Cese revertido antes de su fecha: la relación vuelve a «Activa» (ME-01)',
        ],
        self::OFFBOARDING_TASK_COMPLETED => ['version' => 1, 'required_fields' => ['process_id', 'task_id', 'employment_id', 'task_kind'], 'description' => 'Tarea de salida completada por su responsable o por el sistema; recalcula el avance (ME-09)'],
        self::OFFBOARDING_ACCESS_REVOKED => ['version' => 1, 'required_fields' => ['process_id', 'employment_id', 'outcome'], 'description' => 'Accesos internos desactivados en la fecha de cese; queda el acceso de ex colaborador (RN-OFF-02)'],
        self::OFFBOARDING_COMPLETED => ['version' => 1, 'required_fields' => ['process_id', 'employment_id', 'termination_id'], 'description' => 'Proceso de salida cerrado con tareas, liquidación pagada y documentos entregados (RN-OFF-06)'],
        self::OFFBOARDING_EXIT_SURVEY_REQUESTED => ['version' => 1, 'required_fields' => ['process_id', 'employment_id', 'person_id', 'send_on'], 'description' => 'Encuesta de salida por enviar con el módulo de encuestas (RN-OFF-09)'],
        self::OFFBOARDING_ASSETS_PENDING => ['version' => 1, 'required_fields' => ['process_id', 'employment_id', 'pending_assets'], 'description' => 'Activos o EPP sin devolver al iniciar la salida: se informa a liquidación para el descuento según política y norma (RN-OFF-04)'],
        self::EMPLOYEE_PROMOTED => [
            'version' => 1,
            'required_fields' => ['employment_id', 'personnel_action_id', 'effective_on', 'updated_fields'],
            'description' => 'Promoción aplicada (cambio de puesto) con su movimiento de personal (HIS-2)',
        ],
        self::EMPLOYEE_TRANSFERRED => [
            'version' => 1,
            'required_fields' => ['employment_id', 'personnel_action_id', 'effective_on', 'updated_fields'],
            'description' => 'Traslado aplicado (unidad, sede o posición) con su movimiento de personal (HIS-2)',
        ],
        self::PERSONNEL_ACTION_REQUESTED => [
            'version' => 1,
            'required_fields' => ['personnel_action_id', 'employment_id', 'kind', 'effective_on', 'status'],
            'description' => 'Movimiento de personal registrado: aplicado, programado o en aprobación (HIS-2)',
        ],
        self::PERSONNEL_ACTION_CANCELLED => [
            'version' => 1,
            'required_fields' => ['personnel_action_id', 'employment_id'],
            'description' => 'Movimiento programado o en aprobación anulado antes de aplicarse (HIS-4)',
        ],
        self::EMPLOYMENT_RETROACTIVE_CHANGE => [
            'version' => 1,
            'required_fields' => ['employment_id', 'personnel_action_id', 'affected_from', 'affected_to'],
            'description' => 'Cambio con fecha pasada: rango de fechas afectado para recalcular planilla y asistencia sin alterar periodos cerrados (HIS-4 · RN-HIS-05)',
        ],
        self::EMPLOYEE_COMPENSATION_CHANGED => [
            'version' => 1,
            'required_fields' => ['employment_id', 'new_amount', 'currency', 'effective_from'],
            'description' => 'Cambio de sueldo registrado',
        ],
        self::LEAVE_REQUESTED => [
            'version' => 1,
            'required_fields' => ['leave_id', 'employee_id', 'start_date', 'end_date'],
            'description' => 'Solicitud de ausencia o vacación creada',
        ],
        self::LEAVE_APPROVED => [
            'version' => 1,
            'required_fields' => ['leave_id', 'employee_id', 'approved_by'],
            'description' => 'Solicitud de vacación o ausencia aprobada',
        ],
        self::LEAVE_REJECTED => [
            'version' => 1,
            'required_fields' => ['leave_id', 'employee_id', 'rejected_by', 'reason'],
            'description' => 'Solicitud de vacación rechazada',
        ],
        self::LEAVE_CANCELLED => [
            'version' => 1,
            'required_fields' => ['leave_id', 'employee_id'],
            'description' => 'Solicitud de vacación cancelada',
        ],
        self::LEAVE_STARTED => [
            'version' => 1,
            'required_fields' => ['leave_id', 'employee_id', 'start_date', 'end_date', 'days'],
            'description' => 'Empezó el goce de una vacación aprobada (VAC-3)',
        ],
        self::LEAVE_COMPLETED => [
            'version' => 1,
            'required_fields' => ['leave_id', 'employee_id', 'start_date', 'end_date'],
            'description' => 'Terminó el goce de una vacación (VAC-3)',
        ],
        self::LEAVE_BALANCE_ADJUSTED => [
            'version' => 1,
            'required_fields' => ['employment_id', 'entry_id', 'days', 'reason'],
            'description' => 'RRHH ajustó el saldo de vacaciones con motivo y sustento (RN-VAC-13)',
        ],
        self::LEAVE_PERIOD_EARNED => [
            'version' => 1,
            'required_fields' => ['employment_id', 'period_id', 'period_start', 'period_end', 'days'],
            'description' => 'Se completó un año vacacional y sus días pasaron al saldo',
        ],
        self::LEAVE_PERIOD_EXPIRING => [
            'version' => 1,
            'required_fields' => ['employment_id', 'period_id', 'enjoy_by', 'available_days'],
            'description' => 'Un periodo vacacional venció sin gozarse por completo (RN-VAC-09)',
        ],
        self::SCHEDULE_ASSIGNED => ['version' => 1, 'required_fields' => ['employment_id', 'work_schedule_id', 'effective_from'], 'description' => 'Horario del trabajador asignado desde una fecha (TUR-1)'],
        self::SHIFTS_PUBLISHED => ['version' => 1, 'required_fields' => ['employment_id', 'from', 'to', 'days'], 'description' => 'Turnos de un trabajador publicados: rigen para asistencia (RN-TUR-04)'],
        self::SHIFT_CHANGED => ['version' => 1, 'required_fields' => ['shift_assignment_id', 'employment_id', 'date', 'status', 'shift_id'], 'description' => 'Turno publicado cambiado o retirado (RN-TUR-05)'],
        self::SHIFT_SWAP_REQUESTED => ['version' => 1, 'required_fields' => ['shift_swap_request_id', 'requester_employment_id', 'counterpart_employment_id', 'date'], 'description' => 'Intercambio de turno propuesto a un compañero (TUR-6)'],
        self::SHIFT_SWAP_APPROVED => ['version' => 1, 'required_fields' => ['shift_swap_request_id', 'requester_employment_id', 'counterpart_employment_id', 'date'], 'description' => 'Intercambio de turno aprobado: ambos turnos actualizados (TUR-6)'],
        self::ATTENDANCE_PUNCHED => [
            'version' => 1,
            'required_fields' => ['punch_id', 'employee_id', 'punch_time', 'direction'],
            'description' => 'Marcación registrada',
        ],
        self::ATTENDANCE_PERIOD_CLOSED => [
            'version' => 1,
            'required_fields' => ['period_id', 'cutoff_date'],
            'description' => 'Cierre de asistencia de periodo',
        ],
        self::ATTENDANCE_PERIOD_REOPENED => ['version' => 1, 'required_fields' => ['period_id', 'reason'], 'description' => 'Asistencia de un periodo reabierta con motivo (RN-ASI-13)'],
        self::ATTENDANCE_DAY_CALCULATED => ['version' => 1, 'required_fields' => ['attendance_day_id', 'employment_id', 'date', 'status'], 'description' => 'Día de asistencia calculado o recalculado (ASI-8)'],
        self::ATTENDANCE_ABSENCE_DETECTED => ['version' => 1, 'required_fields' => ['attendance_day_id', 'employment_id', 'date'], 'description' => 'Falta injustificada detectada al cerrar el día (RN-ASI-05)'],
        self::ATTENDANCE_CORRECTION_REQUESTED => ['version' => 1, 'required_fields' => ['correction_request_id', 'employment_id', 'date', 'kind'], 'description' => 'Regularización de marca solicitada (ASI-9)'],
        self::ATTENDANCE_CORRECTION_APPROVED => ['version' => 1, 'required_fields' => ['correction_request_id', 'employment_id', 'date', 'punch_id'], 'description' => 'Regularización aprobada: marca correctiva enlazada a la original (ASI-9, RN-ASI-01)'],
        self::OVERTIME_REQUESTED => ['version' => 1, 'required_fields' => ['overtime_request_id', 'employment_id', 'date', 'minutes'], 'description' => 'Horas extra solicitadas antes o después de trabajarlas (BHO-1)'],
        self::OVERTIME_DECIDED => ['version' => 1, 'required_fields' => ['overtime_request_id', 'employment_id', 'date', 'status'], 'description' => 'Horas extra aprobadas o rechazadas por el jefe (BHO-1)'],
        self::TIME_BANK_CREDITED => ['version' => 1, 'required_fields' => ['time_bank_entry_id', 'employment_id', 'date', 'minutes'], 'description' => 'Sobretiempo aprobado para compensación acreditado (o corregido) en la bolsa de horas (BHO-3)'],
        self::TIME_BANK_USED => ['version' => 1, 'required_fields' => ['time_bank_entry_id', 'employment_id', 'absence_request_id', 'minutes'], 'description' => 'Descanso compensatorio descontado de la bolsa de horas (BHO-4)'],
        self::TIME_BANK_EXPIRED => ['version' => 1, 'required_fields' => ['time_bank_entry_id', 'employment_id', 'minutes', 'tier'], 'description' => 'Saldo vencido de la bolsa enviado a planilla como horas extra por pagar (BHO-5, RN-BHO-04)'],
        self::TIMESHEET_SUBMITTED => ['version' => 1, 'required_fields' => ['timesheet_id', 'employment_id', 'period_start'], 'description' => 'Hoja de tiempo enviada a aprobación (TSH-2)'],
        self::TIMESHEET_APPROVED => ['version' => 1, 'required_fields' => ['timesheet_id', 'employment_id', 'period_start'], 'description' => 'Hoja de tiempo aprobada; alimenta el costeo (TSH-3)'],
        self::TIMESHEET_RETURNED => ['version' => 1, 'required_fields' => ['timesheet_id', 'employment_id', 'period_start', 'reason'], 'description' => 'Hoja de tiempo devuelta con observaciones (TSH-3)'],
        self::PAYROLL_CALCULATED => [
            'version' => 1,
            'required_fields' => ['payroll_run_id', 'total_net', 'currency'],
            'description' => 'Cálculo de periodo de planilla completado',
        ],
        self::PAYROLL_PERIOD_OPENED => [
            'version' => 1,
            'required_fields' => ['period_id', 'payroll_group_id'],
            'description' => 'Periodo de planilla abierto',
        ],
        self::PAYROLL_SUBMITTED => [
            'version' => 1,
            'required_fields' => ['period_id'],
            'description' => 'Periodo de planilla enviado a aprobación',
        ],
        self::PAYROLL_RETURNED => [
            'version' => 1,
            'required_fields' => ['period_id', 'reason'],
            'description' => 'Periodo de planilla devuelto al cálculo con observaciones',
        ],
        self::PAYROLL_REOPENED => [
            'version' => 1,
            'required_fields' => ['period_id', 'reason'],
            'description' => 'Periodo de planilla cerrado reabierto (sin declaración presentada ni pago)',
        ],
        self::PAYROLL_APPROVED => [
            'version' => 1,
            'required_fields' => ['payroll_run_id', 'approved_by'],
            'description' => 'Periodo de planilla aprobado',
        ],
        self::PAYROLL_CLOSED => [
            'version' => 1,
            'required_fields' => ['payroll_run_id', 'closed_at'],
            'description' => 'Periodo de nómina cerrado definitivamente',
        ],
        self::ACCOUNTING_PROVISION_POSTED => ['version' => 1, 'required_fields' => ['provision_run_id', 'legal_entity_id', 'period_code'], 'description' => 'Provisión mensual de beneficios calculada'],
        self::ACCOUNTING_ENTRY_GENERATED => ['version' => 1, 'required_fields' => ['journal_entry_id', 'source', 'period_code'], 'description' => 'Asiento contable generado'],
        self::ACCOUNTING_ENTRY_EXPORTED => ['version' => 1, 'required_fields' => ['journal_entry_id', 'export_id', 'channel'], 'description' => 'Asiento contable exportado a archivo o enviado al ERP'],
        self::CONTRACTOR_CREATED => ['version' => 1, 'required_fields' => ['contractor_id', 'legal_entity_id'], 'description' => 'Prestador de servicios (locador) registrado'],
        self::FEE_RECEIPT_REGISTERED => ['version' => 1, 'required_fields' => ['contractor_invoice_id', 'contractor_id'], 'description' => 'Recibo por honorarios registrado'],
        self::FEE_RECEIPT_APPROVED => ['version' => 1, 'required_fields' => ['contractor_invoice_id', 'contractor_id'], 'description' => 'Conformidad del servicio dada al recibo por honorarios'],
        self::FEE_RECEIPT_PAID => ['version' => 1, 'required_fields' => ['contractor_invoice_id', 'contractor_id', 'paid_on'], 'description' => 'Recibo por honorarios pagado con su retención'],
        self::LOAN_DISBURSED => ['version' => 1, 'required_fields' => ['loan_id', 'employment_id'], 'description' => 'Préstamo desembolsado con su cronograma'],
        self::LOAN_INSTALLMENT_RESCHEDULED => ['version' => 1, 'required_fields' => ['loan_id', 'installment_id', 'pending_amount'], 'description' => 'Cuota descontada en parte por el tope; el saldo pasa a una cuota nueva'],
        self::AGRARIAN_SEASON_CALL_SENT => ['version' => 1, 'required_fields' => ['season_call_id', 'legal_entity_id', 'invitees'], 'description' => 'Convocatoria de temporada agraria enviada a los extrabajadores con derecho preferencial (RN-PE-AGR-09)'],
        self::LOAN_PAID_OFF => ['version' => 1, 'required_fields' => ['loan_id', 'employment_id'], 'description' => 'Préstamo pagado por completo'],
        self::ADVANCE_PAID => ['version' => 1, 'required_fields' => ['advance_id', 'employment_id'], 'description' => 'Adelanto pagado; su descuento queda en el periodo indicado'],
        self::ADVANCE_DEDUCTED => ['version' => 1, 'required_fields' => ['advance_id', 'period_id'], 'description' => 'Adelanto descontado al cerrar el periodo'],
        self::REQUISITION_CREATED => ['version' => 1, 'required_fields' => ['requisition_id'], 'description' => 'Vacante enviada a aprobación (ME-05)'],
        self::REQUISITION_APPROVED => ['version' => 1, 'required_fields' => ['requisition_id'], 'description' => 'Vacante aprobada'],
        self::REQUISITION_PUBLISHED => ['version' => 1, 'required_fields' => ['requisition_id', 'position_id'], 'description' => 'Vacante publicada; su posición pasa a reclutamiento'],
        self::REQUISITION_ON_HOLD => ['version' => 1, 'required_fields' => ['requisition_id'], 'description' => 'Vacante pausada: sale del portal y conserva sus postulaciones'],
        self::REQUISITION_CLOSED => ['version' => 1, 'required_fields' => ['requisition_id', 'position_id', 'status'], 'description' => 'Vacante cubierta o cancelada; si se cancela, la posición sale de reclutamiento'],
        self::INTERVIEW_SCHEDULED => ['version' => 1, 'required_fields' => ['interview_id', 'application_id'], 'description' => 'Entrevista agendada: invitación con archivo de calendario a entrevistadores y candidato (ENT-1)'],
        self::INTERVIEW_RESCHEDULED => ['version' => 1, 'required_fields' => ['interview_id', 'application_id'], 'description' => 'Entrevista reprogramada: nueva invitación y enlace del candidato'],
        self::INTERVIEW_CANCELLED => ['version' => 1, 'required_fields' => ['interview_id', 'application_id'], 'description' => 'Entrevista cancelada con motivo; se retira del calendario'],
        self::INTERVIEW_COMPLETED => ['version' => 1, 'required_fields' => ['interview_id', 'application_id', 'status'], 'description' => 'Entrevista realizada o con inasistencia del candidato'],
        self::INTERVIEW_CANDIDATE_RESPONDED => ['version' => 1, 'required_fields' => ['interview_id', 'response'], 'description' => 'El candidato confirmó o pidió reprogramar desde su enlace'],
        self::SCORECARD_SUBMITTED => ['version' => 1, 'required_fields' => ['scorecard_id', 'interview_id'], 'description' => 'Un entrevistador envió su evaluación (ENT-3)'],
        self::OFFER_CREATED => ['version' => 1, 'required_fields' => ['offer_id', 'application_id'], 'description' => 'Oferta enviada a revisión (ME-07)'],
        self::OFFER_APPROVED => ['version' => 1, 'required_fields' => ['offer_id', 'application_id'], 'description' => 'Oferta aprobada'],
        self::OFFER_SENT => ['version' => 1, 'required_fields' => ['offer_id', 'application_id', 'expires_at'], 'description' => 'Oferta enviada al candidato con enlace seguro y vencimiento; el enlace viaja cifrado'],
        self::OFFER_DECLINED => ['version' => 1, 'required_fields' => ['offer_id', 'application_id'], 'description' => 'El candidato rechazó la oferta'],
        self::OFFER_EXPIRED => ['version' => 1, 'required_fields' => ['offer_id', 'application_id'], 'description' => 'Oferta vencida sin respuesta (RN-ENT-05)'],
        self::OFFER_WITHDRAWN => ['version' => 1, 'required_fields' => ['offer_id', 'application_id'], 'description' => 'Oferta retirada; una versión nueva puede reemplazarla (RN-ENT-07)'],
        self::APPLICATION_CLOSING_NOTICE => ['version' => 1, 'required_fields' => ['application_id', 'email_enc'], 'description' => 'Aviso de cierre del proceso a un candidato no elegido; el correo viaja cifrado (ENT-6)'],
        self::JOB_POSTING_SYNC_REQUESTED => ['version' => 1, 'required_fields' => ['job_posting_id', 'operation'], 'description' => 'Publicar o retirar una oferta en una bolsa de empleo externa por el adaptador'],
        self::REVIEW_CYCLE_LAUNCHED => ['version' => 1, 'required_fields' => ['cycle_id', 'participants'], 'description' => 'Campaña de evaluación lanzada: población congelada y evaluaciones creadas'],
        self::REVIEW_CYCLE_EVALUATION_CLOSED => ['version' => 1, 'required_fields' => ['cycle_id'], 'description' => 'Campaña de evaluación en calibración: respuestas bloqueadas y resultados calculados'],
        self::REVIEW_CYCLE_CANCELLED => ['version' => 1, 'required_fields' => ['cycle_id', 'reason'], 'description' => 'Campaña de evaluación cancelada con motivo'],
        self::REVIEW_CYCLE_CLOSED => ['version' => 1, 'required_fields' => ['cycle_id'], 'description' => 'Campaña de evaluación cerrada: sus resultados quedan como insumo de desarrollo, 9-box y compensación (RN-DES-09)'],
        self::REVIEW_ASSIGNED => ['version' => 1, 'required_fields' => ['review_id', 'cycle_id', 'relationship'], 'description' => 'Evaluación asignada a un evaluador'],
        self::REVIEW_STARTED => ['version' => 1, 'required_fields' => ['review_id', 'cycle_id'], 'description' => 'El evaluador empezó una evaluación'],
        self::REVIEW_SUBMITTED => ['version' => 1, 'required_fields' => ['review_id', 'cycle_id'], 'description' => 'Evaluación enviada; ya no se edita salvo reapertura (RN-DES-03)'],
        self::REVIEW_REOPENED => ['version' => 1, 'required_fields' => ['review_id', 'cycle_id', 'reason'], 'description' => 'Evaluación reabierta por RRHH con motivo'],
        self::REVIEW_CALIBRATED => ['version' => 1, 'required_fields' => ['participant_id', 'cycle_id'], 'description' => 'Resultado ajustado en calibración con valor original, nuevo y motivo (RN-DES-05)'],
        self::SALARY_BAND_CHANGED => ['version' => 1, 'required_fields' => ['band_key', 'salary_band_id', 'valid_from'], 'description' => 'Banda salarial creada, cambiada con fecha efectiva o cerrada'],
        self::COMPENSATION_CYCLE_LAUNCHED => ['version' => 1, 'required_fields' => ['cycle_id', 'participants'], 'description' => 'Campaña de revisión salarial lanzada: los jefes pueden proponer'],
        self::COMPENSATION_CYCLE_PROPOSALS_SUBMITTED => ['version' => 1, 'required_fields' => ['cycle_id'], 'description' => 'Propuestas cerradas: pasa a revisión de RRHH'],
        self::COMPENSATION_CYCLE_APPROVED => ['version' => 1, 'required_fields' => ['cycle_id'], 'description' => 'Campaña aprobada por dirección'],
        self::COMPENSATION_CYCLE_APPLIED => ['version' => 1, 'required_fields' => ['cycle_id', 'applied'], 'description' => 'Aumentos aprobados registrados como compensación con vigencia'],
        self::COMPENSATION_CYCLE_CANCELLED => ['version' => 1, 'required_fields' => ['cycle_id', 'reason'], 'description' => 'Campaña cancelada sin efectos en sueldos'],
        self::PAY_EQUITY_POLICY_PUBLISHED => ['version' => 1, 'required_fields' => ['salary_policy_id', 'legal_entity_id', 'version'], 'description' => 'Política salarial publicada y comunicada'],
        self::PAY_EQUITY_COMMUNICATION_ACKNOWLEDGED => ['version' => 1, 'required_fields' => ['communication_id', 'employment_id'], 'description' => 'Acuse de la política salarial registrado'],
        self::REVIEW_PUBLISHED => ['version' => 1, 'required_fields' => ['cycle_id', 'participants'], 'description' => 'Resultados publicados al jefe y al evaluado'],
        self::REVIEW_ACKNOWLEDGED => ['version' => 1, 'required_fields' => ['participant_id', 'cycle_id'], 'description' => 'El evaluado dio acuse de sus resultados'],
        self::REVIEW_CANCELLED => ['version' => 1, 'required_fields' => ['review_id', 'cycle_id'], 'description' => 'Evaluación cancelada (por RRHH o por el cese del evaluado o del evaluador, RN-DES-07)'],
        self::ADVANCE_PAYOUT_REQUESTED => ['version' => 1, 'required_fields' => ['advance_id', 'employment_id'], 'description' => 'Pago de un adelanto por billetera digital ordenado; sale por el adaptador con idempotencia (RN-PRE-09)'],
        self::ADVANCE_PAYOUT_REJECTED => ['version' => 1, 'required_fields' => ['advance_id', 'employment_id', 'reason'], 'description' => 'La billetera rechazó el pago de un adelanto; el adelanto se revierte'],
        self::PAYROLL_PAID => [
            'version' => 1,
            'required_fields' => ['period_id', 'paid_at', 'batches'],
            'description' => 'Pago del periodo de planilla registrado con sus lotes confirmados',
        ],
        self::SETTLEMENT_CALCULATED => ['version' => 1, 'required_fields' => ['settlement_id', 'employment_id', 'termination_date'], 'description' => 'Liquidación de beneficios sociales calculada o recalculada con su traza (ME-23)'],
        self::SETTLEMENT_APPROVED => ['version' => 1, 'required_fields' => ['settlement_id', 'employment_id', 'approved_by'], 'description' => 'Liquidación aprobada por alguien distinto de quien la calculó: queda inmutable (RN-LIQ-06, RN-LIQ-07)'],
        self::SETTLEMENT_PAID => ['version' => 1, 'required_fields' => ['settlement_id', 'employment_id', 'paid_on', 'on_time'], 'description' => 'Liquidación pagada: dispara documentos de cese y bajas en T-Registro y seguros (RN-LIQ-08)'],
        self::SETTLEMENT_DOCUMENTS_ISSUED => ['version' => 1, 'required_fields' => ['settlement_id', 'employment_id', 'document_ids'], 'description' => 'Documentos de cese firmados entregados y publicados en el portal del ex colaborador (LIQ-4)'],
        self::SETTLEMENT_VOIDED => ['version' => 1, 'required_fields' => ['settlement_id', 'employment_id', 'reason'], 'description' => 'Liquidación anulada antes de aprobarse (cese revertido)'],
        self::SETTLEMENT_PAYMENT_DUE => ['version' => 1, 'required_fields' => ['settlement_id', 'employment_id', 'due_at'], 'description' => 'El plazo legal de pago de una liquidación está por vencer o venció sin pago (RN-LIQ-02)'],
        self::EXTERNAL_INCOME_VALIDATED => [
            'version' => 1,
            'required_fields' => ['declaration_id', 'employment_id', 'fiscal_year', 'applies_from_month'],
            'description' => 'Declaración jurada de rentas de otros empleadores validada; aplica desde el mes indicado y no rectifica meses cerrados',
        ],
        self::FIFTH_REFUND_PAID => [
            'version' => 1,
            'required_fields' => ['refund_id', 'employment_id', 'fiscal_year', 'amount'],
            'description' => 'Exceso de retención de quinta devuelto al trabajador (asiento refund en el libro de retenciones)',
        ],
        self::FIFTH_REFUND_COMPENSATED => [
            'version' => 1,
            'required_fields' => ['refund_id', 'compensated_amount', 'compensation_period'],
            'description' => 'Devolución de quinta compensada contra las retenciones del periodo tributario',
        ],
        self::FIFTH_REFUND_REQUESTED => [
            'version' => 1,
            'required_fields' => ['refund_id', 'authority_refund_reference'],
            'description' => 'Saldo no compensado de una devolución de quinta solicitado a la administración tributaria',
        ],
        self::FIFTH_REFUND_CLOSED => [
            'version' => 1,
            'required_fields' => ['refund_id'],
            'description' => 'Devolución de quinta cerrada (saldo en cero o resolución de la autoridad)',
        ],
        self::FILING_STATUS_CHANGED => [
            'version' => 1,
            'required_fields' => ['filing_id', 'kind', 'period_code', 'status'],
            'description' => 'Declaración o archivo oficial que cambió de estado (generado, validado, presentado, aceptado, observado o rectificado)',
        ],
        self::TREGISTRO_PENDING => [
            'version' => 1,
            'required_fields' => ['registry_event_id', 'kind', 'due_on'],
            'description' => 'Novedad del T-Registro pendiente con su fecha límite',
        ],
        self::PAYROLL_ANOMALY_DETECTED => [
            'version' => 1,
            'required_fields' => ['payroll_run_id', 'period_id', 'count', 'critical'],
            'description' => 'Anomalías detectadas en el cálculo frente al periodo anterior',
        ],
        self::PAYSLIP_PUBLISHED => [
            'version' => 1,
            'required_fields' => ['payslip_id', 'employee_id', 'period_id'],
            'description' => 'Boleta publicada y lista para entrega',
        ],
        self::CANDIDATE_APPLIED => ['version' => 1, 'required_fields' => ['application_id', 'candidate_id', 'requisition_id'], 'description' => 'Postulación recibida (portal público, interna o referida); al candidato externo se le confirma la recepción con su enlace de seguimiento, que viaja cifrado (ATS-4)'],
        self::APPLICATION_STAGE_CHANGED => ['version' => 1, 'required_fields' => ['application_id', 'requisition_id', 'status'], 'description' => 'La postulación cambió de etapa en el tablero (ME-06, ATS-5)'],
        self::APPLICATION_REJECTED => ['version' => 1, 'required_fields' => ['application_id', 'requisition_id', 'reason_code'], 'description' => 'Postulación descartada con motivo del catálogo (RN-ATS-06)'],
        self::APPLICATION_WITHDRAWN => ['version' => 1, 'required_fields' => ['application_id', 'requisition_id'], 'description' => 'El candidato o el reclutador retiró la postulación (ME-06)'],
        self::CANDIDATE_ANONYMIZED => ['version' => 1, 'required_fields' => ['candidate_id'], 'description' => 'Datos personales del candidato anonimizados al vencer su plazo o a pedido (RN-ATS-04)'],
        self::CANDIDATE_MESSAGE_REQUESTED => ['version' => 1, 'required_fields' => ['application_id', 'email_enc', 'subject', 'body'], 'description' => 'Mensaje al correo del candidato (acción automática de etapa o mensaje de cierre); el correo viaja cifrado (ATS-5)'],
        self::CANDIDATE_HIRED => [
            'version' => 1,
            'required_fields' => ['candidate_id', 'job_opening_id'],
            'description' => 'Candidato seleccionado y contratado',
        ],
        self::OFFER_ACCEPTED => [
            'version' => 1,
            'required_fields' => ['offer_id', 'candidate_id'],
            'description' => 'Oferta laboral aceptada',
        ],
        self::USER_PASSWORD_RESET_REQUESTED => [
            'version' => 1,
            'required_fields' => ['user_id', 'user_token_id', 'token_enc', 'expires_at'],
            'description' => 'Se solicitó el enlace de recuperación de clave (token cifrado, nunca en claro)',
        ],
        self::APPROVAL_REQUESTED => [
            'version' => 1,
            'required_fields' => ['approval_request_id', 'subject_type', 'subject_id'],
            'description' => 'Solicitud de aprobación iniciada y asignada al primer nivel',
        ],
        self::APPROVAL_STEP_APPROVED => [
            'version' => 1,
            'required_fields' => ['approval_request_id', 'subject_type', 'subject_id'],
            'description' => 'Un nivel de la aprobación quedó aprobado',
        ],
        self::APPROVAL_APPROVED => [
            'version' => 1,
            'required_fields' => ['approval_request_id', 'subject_type', 'subject_id'],
            'description' => 'Aprobación final: el módulo de origen ejecuta su transición',
        ],
        self::APPROVAL_REJECTED => [
            'version' => 1,
            'required_fields' => ['approval_request_id', 'subject_type', 'subject_id'],
            'description' => 'Aprobación rechazada con motivo',
        ],
        self::APPROVAL_ESCALATED => [
            'version' => 1,
            'required_fields' => ['approval_request_id', 'subject_type', 'subject_id'],
            'description' => 'Tarea vencida reasignada por escalamiento',
        ],
        self::APPROVAL_CANCELLED => [
            'version' => 1,
            'required_fields' => ['approval_request_id', 'subject_type', 'subject_id'],
            'description' => 'Solicitud cancelada antes de la decisión final',
        ],
        self::APPROVAL_REMINDER => [
            'version' => 1,
            'required_fields' => ['approval_request_id', 'subject_type', 'subject_id'],
            'description' => 'Recordatorio de tarea de aprobación por vencer',
        ],
        self::APPROVAL_TASK_ASSIGNED => [
            'version' => 1,
            'required_fields' => ['approval_request_id', 'subject_type', 'subject_id', 'task_id'],
            'description' => 'Una tarea de aprobación quedó a cargo de una persona o un rol (nuevo nivel, siguiente turno o delegación)',
        ],
        self::NOTIFICATION_DELIVERY_REQUESTED => [
            'version' => 1,
            'required_fields' => ['delivery_id', 'category', 'locale'],
            'description' => 'Entrega de un aviso por canal externo (correo); la dirección va cifrada en la entrega, no en el evento',
        ],
        self::MESSAGE_SEND_REQUESTED => [
            'version' => 1,
            'required_fields' => ['delivery_id', 'template_code', 'locale', 'variables_enc'],
            'description' => 'Mensaje directo por SMS/WhatsApp; el número va cifrado en la entrega y las variables cifradas en el evento',
        ],
        self::MESSAGE_TEMPLATE_APPROVAL_REQUESTED => [
            'version' => 1,
            'required_fields' => ['template_id'],
            'description' => 'Plantilla de WhatsApp enviada a aprobación del proveedor',
        ],
        self::MESSAGE_RECEIVED => [
            'version' => 1,
            'required_fields' => ['channel', 'from_enc', 'body_enc', 'provider', 'provider_message_id'],
            'description' => 'Mensaje entrante por SMS/WhatsApp (remitente y texto cifrados)',
        ],
        self::WHATSAPP_REPLY_REQUESTED => [
            'version' => 1,
            'required_fields' => ['message_id'],
            'description' => 'Respuesta de la conversación de WhatsApp por enviar (el texto va cifrado en el mensaje, no en el evento)',
        ],
        self::WHATSAPP_LINKED => [
            'version' => 1,
            'required_fields' => ['contact_id', 'person_id'],
            'description' => 'Número de WhatsApp vinculado a una persona',
        ],
        self::WHATSAPP_UNLINKED => [
            'version' => 1,
            'required_fields' => ['contact_id', 'reason'],
            'description' => 'Número de WhatsApp desvinculado (portal, RRHH o cese)',
        ],
        self::WHATSAPP_HANDOFF_REQUESTED => [
            'version' => 1,
            'required_fields' => ['conversation_id'],
            'description' => 'Conversación de WhatsApp derivada a RRHH',
        ],
        self::EMAIL_SENDER_VERIFICATION_REQUESTED => [
            'version' => 1,
            'required_fields' => ['channel_id'],
            'description' => 'Verificar en el proveedor el remitente de correo propio de la organización',
        ],
        self::EMAIL_ADDRESS_BOUNCED => [
            'version' => 1,
            'required_fields' => ['user_id', 'delivery_id', 'kind'],
            'description' => 'Una dirección de correo rebotó o se quejó: ya no se usa y se avisa a RRHH (la dirección no viaja en el evento)',
        ],
        self::AUDIT_INTEGRITY_FAILED => [
            'version' => 1,
            'required_fields' => ['check_id', 'issues_count'],
            'description' => 'La verificación programada encontró entradas de auditoría alteradas o faltantes',
        ],
        self::TASK_ASSIGNED => [
            'version' => 1,
            'required_fields' => ['task_id'],
            'description' => 'Tarea interna asignada a una persona o a un rol',
        ],
        self::TASK_OVERDUE => [
            'version' => 1,
            'required_fields' => ['task_id', 'due_on'],
            'description' => 'Tarea interna vencida sin completar (se avisa una vez)',
        ],
        self::IMPORT_VALIDATED => [
            'version' => 1,
            'required_fields' => ['import_job_id', 'entity', 'valid_rows', 'error_rows'],
            'description' => 'Importación validada: vista previa lista (con o sin filas con error)',
        ],
        self::IMPORT_STARTED => [
            'version' => 1,
            'required_fields' => ['import_job_id', 'entity'],
            'description' => 'Importación confirmada: se procesa en segundo plano por lotes',
        ],
        self::IMPORT_COMPLETED => [
            'version' => 1,
            'required_fields' => ['import_job_id', 'entity', 'imported_rows'],
            'description' => 'Importación terminada con su informe de lote',
        ],
        self::IMPORT_FAILED => [
            'version' => 1,
            'required_fields' => ['import_job_id', 'entity'],
            'description' => 'Importación fallida: se deshizo lo que alcanzó a cargar',
        ],
        self::IMPORT_REVERTED => [
            'version' => 1,
            'required_fields' => ['import_job_id', 'entity', 'reverted_rows'],
            'description' => 'Lote importado deshecho',
        ],
        self::COUNTRY_PACK_APPLIED => [
            'version' => 1,
            'required_fields' => ['country_pack_code', 'version', 'created'],
            'description' => 'Paquete de país aplicado a la organización con lo que creó cada parte (IMP-4)',
        ],
        self::COUNTRY_PACK_ACTIVATED => ['version' => 1, 'required_fields' => ['country_pack_code', 'version', 'legal_entity_id'], 'description' => 'Paquete de país activado para una empresa de la organización (PAI-1, RN-PAI-02)'],
        self::PARTNER_CLIENT_LINKED => ['version' => 1, 'required_fields' => ['partner_firm_id', 'grant_id', 'role_id'], 'description' => 'La organización autorizó a un estudio contable con un rol y alcance (EST-2)'],
        self::PARTNER_DELEGATION_REVOKED => ['version' => 1, 'required_fields' => ['partner_firm_id', 'grant_id'], 'description' => 'La organización revocó el acceso del estudio contable; sus cuentas y sesiones quedaron cerradas (EST-2, RN-EST-02)'],
        self::PARTNER_BATCH_EXECUTED => ['version' => 1, 'required_fields' => ['batch_run_id', 'action', 'succeeded', 'failed'], 'description' => 'Acción en lote del estudio contable sobre sus clientes, con resultado separado por cliente (EST-3, RN-EST-03)'],
        self::ONBOARDING_SETUP_COMPLETED => [
            'version' => 1,
            'required_fields' => ['steps'],
            'description' => 'Puesta en marcha guiada terminada: todos los pasos hechos u omitidos (IMP-3)',
        ],
        self::PREBOARDING_INVITED => ['version' => 1, 'required_fields' => ['process_id', 'submission_id', 'token_enc', 'email_enc'], 'description' => 'Enlace personal de pre-ingreso enviado al futuro colaborador; el token y el correo viajan cifrados (ONB-1)'],
        self::PREBOARDING_CODE_REQUESTED => ['version' => 1, 'required_fields' => ['process_id', 'submission_id', 'code_enc', 'email_enc'], 'description' => 'Código de verificación del pre-ingreso pedido con el documento correcto; viaja cifrado (ONB-1)'],
        self::PREBOARDING_SUBMITTED => ['version' => 1, 'required_fields' => ['process_id', 'submission_id'], 'description' => 'El futuro colaborador envió su pre-ingreso para revisión de RRHH (ONB-1)'],
        self::PREBOARDING_OBSERVED => ['version' => 1, 'required_fields' => ['process_id', 'submission_id', 'item', 'reason'], 'description' => 'RRHH observó un dato o documento del pre-ingreso y vuelve al futuro colaborador con el motivo (ONB-2)'],
        self::PREBOARDING_COMPLETED => ['version' => 1, 'required_fields' => ['process_id', 'submission_id', 'employment_id'], 'description' => 'Pre-ingreso validado y alta confirmada (ONB-2)'],
        self::ONBOARDING_STARTED => ['version' => 1, 'required_fields' => ['process_id', 'employment_id', 'template_id', 'tasks'], 'description' => 'Proceso de onboarding iniciado desde su plantilla al registrarse el alta (ME-08)'],
        self::ONBOARDING_TASK_ASSIGNED => ['version' => 1, 'required_fields' => ['process_id', 'task_id', 'assignee_user_id', 'due_on'], 'description' => 'Tarea de onboarding asignada a su responsable (ONB-4)'],
        self::ONBOARDING_TASK_COMPLETED => ['version' => 1, 'required_fields' => ['process_id', 'task_id', 'progress'], 'description' => 'Tarea de onboarding completada; el avance se recalcula (ME-08)'],
        self::ONBOARDING_PAUSED => ['version' => 1, 'required_fields' => ['process_id', 'reason'], 'description' => 'Proceso de onboarding pausado (ME-08)'],
        self::ONBOARDING_RESUMED => ['version' => 1, 'required_fields' => ['process_id'], 'description' => 'Proceso de onboarding reanudado con fechas recalculadas (ME-08)'],
        self::ONBOARDING_COMPLETED => ['version' => 1, 'required_fields' => ['process_id', 'employment_id'], 'description' => 'Proceso de onboarding cerrado con todas las tareas obligatorias completas (RN-ONB-04)'],
        self::ONBOARDING_CANCELLED => ['version' => 1, 'required_fields' => ['process_id', 'reason'], 'description' => 'Proceso de onboarding cancelado: tareas pendientes anuladas (RN-ONB-07)'],
        self::ONBOARDING_CHECKPOINT_HELD => ['version' => 1, 'required_fields' => ['process_id', 'employment_id', 'day_offset'], 'description' => 'Seguimiento de un hito del onboarding registrado por el jefe o RRHH (ONB-5)'],
        self::ONBOARDING_TASK_OVERDUE => ['version' => 1, 'required_fields' => ['process_id', 'task_id', 'days'], 'description' => 'Tarea de onboarding vencida: se recordó a su responsable (RN-ONB-08)'],
        self::ONBOARDING_TASK_ESCALATED => ['version' => 1, 'required_fields' => ['process_id', 'task_id', 'days'], 'description' => 'Tarea de onboarding vencida más allá del plazo de escalamiento: se avisó al jefe y a RRHH (RN-ONB-08)'],
        self::PROBATION_REVIEW_REQUESTED => ['version' => 1, 'required_fields' => ['probation_review_id', 'employment_id', 'probation_ends_on'], 'description' => 'Evaluación del periodo de prueba creada para el jefe antes de su vencimiento (ONB-6, RN-ONB-10)'],
        self::PROBATION_REVIEW_SUBMITTED => ['version' => 1, 'required_fields' => ['probation_review_id', 'employment_id', 'recommendation'], 'description' => 'El jefe envió la evaluación del periodo de prueba con su recomendación (ONB-6)'],
        self::PROBATION_DECIDED => ['version' => 1, 'required_fields' => ['probation_review_id', 'employment_id', 'decision', 'decided_by_user_id'], 'description' => 'Decisión del periodo de prueba registrada por una persona, con su autor (ONB-6)'],
        self::ONE_ON_ONE_HELD => ['version' => 1, 'required_fields' => ['meeting_id', 'series_id'], 'description' => 'Se registró una reunión 1:1 como realizada (FBK-1); el contenido no viaja en el evento'],
        self::ONE_ON_ONE_COMMITMENT_CREATED => ['version' => 1, 'required_fields' => ['item_id', 'meeting_id'], 'description' => 'Se registró un compromiso en una reunión 1:1 (FBK-1 · FBK-2); el contenido no viaja en el evento'],
        self::FEEDBACK_REQUESTED => ['version' => 1, 'required_fields' => ['feedback_request_id', 'asked_user_id'], 'description' => 'Alguien pidió feedback a otra persona (FBK-3)'],
        self::BENEFIT_ENROLLED => ['version' => 1, 'required_fields' => ['enrollment_id', 'benefit_id', 'employment_id', 'starts_on'], 'description' => 'Inscripción a un beneficio activa (BNF-3)'],
        self::BENEFIT_ENDED => ['version' => 1, 'required_fields' => ['enrollment_id', 'benefit_id', 'employment_id', 'ends_on', 'cause'], 'description' => 'Inscripción a un beneficio terminada a mano, por dejar de ser elegible o por cese (RN-BNF-04)'],
        self::BENEFIT_ELIGIBILITY_CHANGED => ['version' => 1, 'required_fields' => ['employment_id', 'benefit_id', 'eligible', 'effective_on'], 'description' => 'La relación dejó de ser elegible para un beneficio por un cambio de datos (BNF-2)'],
        self::SST_INCIDENT_REPORTED => ['version' => 1, 'required_fields' => ['incident_id', 'kind', 'legal_entity_id'], 'description' => 'Incidente, accidente o enfermedad de SST reportado (SST-1)'],
        self::SST_INCIDENT_CLASSIFIED => ['version' => 1, 'required_fields' => ['incident_id', 'kind', 'severity'], 'description' => 'Incidente clasificado; si es mortal o peligroso abre el plazo de notificación a la autoridad (RN-SST-03)'],
        self::SST_INVESTIGATION_STARTED => ['version' => 1, 'required_fields' => ['incident_id', 'lead_user_id'], 'description' => 'Investigación de un incidente iniciada con su responsable (SST-1)'],
        self::SST_INCIDENT_CLOSED => ['version' => 1, 'required_fields' => ['incident_id', 'kind'], 'description' => 'Incidente cerrado con investigación y medidas verificadas (RN-SST-02)'],
        self::SST_CORRECTIVE_ACTION_CREATED => ['version' => 1, 'required_fields' => ['corrective_action_id', 'source_type', 'responsible_user_id', 'due_on'], 'description' => 'Medida correctiva creada con responsable y plazo (SST-4)'],
        self::SST_CORRECTIVE_ACTION_EXECUTED => ['version' => 1, 'required_fields' => ['corrective_action_id'], 'description' => 'Medida correctiva ejecutada con evidencia, pendiente de verificación (SST-4)'],
        self::SST_CORRECTIVE_ACTION_VERIFIED => ['version' => 1, 'required_fields' => ['corrective_action_id'], 'description' => 'Medida correctiva verificada por alguien distinto del responsable (SST-4)'],
        self::SST_CORRECTIVE_ACTION_OVERDUE => ['version' => 1, 'required_fields' => ['corrective_action_id', 'due_on'], 'description' => 'Medida correctiva vencida sin ejecutar (RN-SST-06)'],
        self::SST_INSPECTION_COMPLETED => ['version' => 1, 'required_fields' => ['inspection_id', 'legal_entity_id', 'findings'], 'description' => 'Inspección de SST completada con sus hallazgos (SST-3)'],
        self::SST_EXAM_EXPIRING => ['version' => 1, 'required_fields' => ['exam_id', 'employment_id', 'next_exam_on'], 'description' => 'Examen médico ocupacional por vencer dentro del aviso (RN-SST-05)'],
        self::SST_MINUTES_SIGNED => ['version' => 1, 'required_fields' => ['meeting_id', 'committee_id', 'minutes_hash'], 'description' => 'Acta de sesión del comité firmada y sellada en el libro inalterable (RN-SST-18)'],
        self::SST_ELECTION_STAGE_CHANGED => ['version' => 1, 'required_fields' => ['election_id', 'stage', 'action'], 'description' => 'Etapa del proceso electoral del comité de SST cumplida (SST-10, ME-46)'],
        self::SST_COMMITTEE_INSTALLED => ['version' => 1, 'required_fields' => ['committee_id', 'election_id', 'legal_entity_id'], 'description' => 'Comité o supervisor de SST instalado tras la elección (RN-SST-20)'],
        self::COMPLIANCE_STATUS_CHANGED => ['version' => 1, 'required_fields' => ['obligation_id', 'legal_entity_id', 'from_status', 'to_status'], 'description' => 'Cambió el semáforo de una obligación laboral, con su explicación en el libro (CUM-2)'],
        self::COMPLIANCE_OBLIGATION_OVERDUE => ['version' => 1, 'required_fields' => ['obligation_id', 'legal_entity_id'], 'description' => 'Una obligación laboral quedó incumplida (CUM-2)'],
        self::INSPECTION_FILE_REQUESTED => ['version' => 1, 'required_fields' => ['inspection_file_id', 'requested_by_user_id'], 'description' => 'Se pidió armar un expediente de inspección; se genera en segundo plano (CUM-6)'],
        self::INSPECTION_FILE_GENERATED => ['version' => 1, 'required_fields' => ['inspection_file_id', 'legal_entity_id', 'manifest_sha256'], 'description' => 'Expediente de inspección armado con índice y huellas (CUM-6)'],
        self::AUTHORITY_REQUEST_REGISTERED => ['version' => 1, 'required_fields' => ['notice_id', 'legal_entity_id', 'deposited_at', 'due_on'], 'description' => 'Notificación de la casilla electrónica registrada con su plazo (CUM-7, RN-CUM-15)'],
        self::AUTHORITY_REQUEST_DUE => ['version' => 1, 'required_fields' => ['notice_id', 'due_on'], 'description' => 'Requerimiento de la autoridad próximo a vencer (CUM-7)'],
        self::UNION_MEMBERSHIP_STARTED => ['version' => 1, 'required_fields' => ['membership_id', 'employment_id', 'valid_from'], 'description' => 'Afiliación sindical vigente; el sindicato no viaja en el evento (SIN-1)'],
        self::UNION_MEMBERSHIP_ENDED => ['version' => 1, 'required_fields' => ['membership_id', 'employment_id', 'valid_to'], 'description' => 'Afiliación sindical terminada; deja de descontarse la cuota (SIN-1, SIN-2)'],
        self::PRIVACY_CONSENT_GRANTED => ['version' => 1, 'required_fields' => ['consent_id', 'purpose_code'], 'description' => 'Consentimiento otorgado sobre una versión publicada del texto (PRI-1)'],
        self::PRIVACY_CONSENT_REVOKED => ['version' => 1, 'required_fields' => ['consent_id', 'purpose_code'], 'description' => 'Consentimiento revocado: el tratamiento asociado se detiene (PRI-1, RN-PRI-02)'],
        self::PRIVACY_REQUEST_RECEIVED => ['version' => 1, 'required_fields' => ['request_id', 'kind', 'due_on'], 'description' => 'Solicitud de derechos recibida con su plazo (PRI-2)'],
        self::PRIVACY_REQUEST_RESOLVED => ['version' => 1, 'required_fields' => ['request_id', 'kind', 'status'], 'description' => 'Solicitud de derechos atendida o denegada (PRI-2)'],
        self::PRIVACY_INCIDENT_OPENED => ['version' => 1, 'required_fields' => ['incident_id', 'notification_due_at'], 'description' => 'Incidente de seguridad de datos registrado con su plazo de notificación (PRI-4)'],
        self::PRIVACY_RETENTION_BATCH_EXECUTED => ['version' => 1, 'required_fields' => ['run_id', 'policy_id', 'affected_count'], 'description' => 'Corrida de retención ejecutada con su informe (PRI-6)'],
        self::BRANDING_UPDATED => ['version' => 1, 'required_fields' => ['branding_id'], 'description' => 'Marca de la organización publicada (WLB-1)'],
        self::INTEGRATION_INSTALLED => ['version' => 1, 'required_fields' => ['integration_id', 'connector_code'], 'description' => 'Integración instalada por la organización (INT-1); no lleva credenciales'],
        self::INTEGRATION_SYNC_REQUESTED => ['version' => 1, 'required_fields' => ['integration_id', 'run_id'], 'description' => 'Sincronización pedida: la ejecuta el marco de integraciones fuera de la solicitud (INT-1)'],
        self::INTEGRATION_SYNC_COMPLETED => ['version' => 1, 'required_fields' => ['integration_id', 'run_id', 'status'], 'description' => 'Sincronización terminada con su resultado (INT-1)'],
        self::INTEGRATION_HEALTH_CHANGED => ['version' => 1, 'required_fields' => ['integration_id', 'status'], 'description' => 'Cambió el estado de una integración, p. ej. pausada por fallos seguidos (RN-INT-06)'],
        self::PAYMENT_BATCH_TRANSMISSION_APPROVED => ['version' => 1, 'required_fields' => ['payroll_payment_batch_id', 'integration_id'], 'description' => 'Envío del lote al banco aprobado por una segunda persona (INT-3); no lleva cuentas ni montos'],
        self::EXTERNAL_ASSESSMENT_REQUESTED => ['version' => 1, 'required_fields' => ['background_check_id', 'integration_id'], 'description' => 'Evaluación externa o verificación de antecedentes pedida (INT-7); no lleva el resultado'],
        self::DOMAIN_VERIFIED => ['version' => 1, 'required_fields' => ['domain_id', 'domain'], 'description' => 'Dominio propio verificado por DNS (WLB-2)'],
        self::COLLECTIVE_AGREEMENT_REGISTERED => ['version' => 1, 'required_fields' => ['agreement_id', 'valid_from', 'valid_to'], 'description' => 'Convenio colectivo vigente con sus cláusulas (SIN-4)'],
        self::COLLECTIVE_AGREEMENT_CLAUSE_ADDED => ['version' => 1, 'required_fields' => ['agreement_id', 'clause_id', 'kind'], 'description' => 'Cláusula agregada a un convenio vigente (SIN-4)'],
        self::COLLECTIVE_AGREEMENT_EXPIRING => ['version' => 1, 'required_fields' => ['agreement_id', 'valid_to'], 'description' => 'Convenio colectivo próximo a vencer; se decide su continuidad (SIN-4)'],
        self::RECOGNITION_GIVEN => ['version' => 1, 'required_fields' => ['recognition_id', 'recipient_employment_ids', 'visibility'], 'description' => 'Reconocimiento dado a una o varias personas (REC-2); el mensaje no viaja en el evento'],
        self::ASSET_CREATED => ['version' => 1, 'required_fields' => ['asset_id', 'code'], 'description' => 'Activo registrado en el inventario (ACT-1)'],
        self::ASSET_ASSIGNED => ['version' => 1, 'required_fields' => ['asset_id', 'assignment_id', 'employment_id', 'assigned_on'], 'description' => 'Activo asignado a un colaborador con acta de entrega por firmar (ACT-2, ME-34)'],
        self::ASSET_RETURNED => ['version' => 1, 'required_fields' => ['asset_id', 'assignment_id', 'employment_id', 'returned_on', 'outcome'], 'description' => 'Activo devuelto con su estado verificado (ACT-2, ME-34)'],
        self::ASSET_SENT_TO_MAINTENANCE => ['version' => 1, 'required_fields' => ['asset_id', 'reason'], 'description' => 'Activo enviado a mantenimiento (ME-34)'],
        self::ASSET_AVAILABLE => ['version' => 1, 'required_fields' => ['asset_id', 'from_status'], 'description' => 'Activo disponible de nuevo tras mantenimiento o recuperación (ME-34)'],
        self::ASSET_LOST => ['version' => 1, 'required_fields' => ['asset_id', 'reason', 'lost_on'], 'description' => 'Activo marcado como perdido con motivo (RN-ACT-05)'],
        self::ASSET_RETIRED => ['version' => 1, 'required_fields' => ['asset_id', 'reason'], 'description' => 'Activo dado de baja con motivo; conserva su historial (RN-ACT-05)'],
        self::PPE_DELIVERED => ['version' => 1, 'required_fields' => ['delivery_id', 'employment_id', 'delivered_on', 'items'], 'description' => 'Entrega de EPP o uniforme registrada; alimenta el registro de equipos de seguridad (ACT-5)'],
        self::PPE_EXPIRING => ['version' => 1, 'required_fields' => ['delivery_item_id', 'employment_id', 'expires_on'], 'description' => 'EPP entregado cercano al fin de su vida útil: se crea la tarea de reposición (RN-ACT-06)'],
        self::EXPENSE_SUBMITTED => ['version' => 1, 'required_fields' => ['report_id', 'employment_id', 'total'], 'description' => 'Informe de gastos enviado al jefe (ME-32)'],
        self::EXPENSE_OBSERVED => ['version' => 1, 'required_fields' => ['report_id', 'employment_id', 'stage'], 'description' => 'Informe de gastos devuelto con observaciones (ME-32)'],
        self::EXPENSE_APPROVED => ['version' => 1, 'required_fields' => ['report_id', 'employment_id', 'reimbursable', 'payment_channel'], 'description' => 'Informe aprobado por finanzas (ME-32)'],
        self::EXPENSE_REJECTED => ['version' => 1, 'required_fields' => ['report_id', 'employment_id', 'reason'], 'description' => 'Informe de gastos rechazado (ME-32)'],
        self::EXPENSE_APPROVED_FOR_PAYROLL => ['version' => 1, 'required_fields' => ['report_id', 'employment_id', 'amount'], 'description' => 'Reembolso aprobado para pagarse por planilla como concepto no remunerativo (RN-GAS-09)'],
        self::EXPENSE_PAID => ['version' => 1, 'required_fields' => ['report_id', 'employment_id', 'paid_on'], 'description' => 'Informe de gastos pagado (ME-32)'],
        self::TRAVEL_ADVANCE_GRANTED => ['version' => 1, 'required_fields' => ['advance_id', 'employment_id', 'amount'], 'description' => 'Anticipo de viáticos entregado (ME-33)'],
        self::TRAVEL_ADVANCE_OVERDUE => ['version' => 1, 'required_fields' => ['advance_id', 'employment_id', 'due_on'], 'description' => 'Anticipo vencido sin rendir (RN-GAS-05)'],
        self::TRAVEL_ADVANCE_SETTLED => ['version' => 1, 'required_fields' => ['advance_id', 'employment_id', 'balance', 'outcome'], 'description' => 'Anticipo rendido con su saldo (ME-33, RN-GAS-06)'],
        self::TRAVEL_ADVANCE_CLOSED => ['version' => 1, 'required_fields' => ['advance_id', 'employment_id'], 'description' => 'Rendición cerrada con la devolución o el reembolso registrados (ME-33)'],
        self::PAYMENT_BATCH_CONFIRMED => ['version' => 1, 'required_fields' => ['batch_id', 'kind', 'paid_item_ids', 'payment_date'], 'description' => 'Lote de pago confirmado por el banco; los módulos que originan los pagos los marcan pagados (GAS-6)'],
        self::RECOGNITION_HIDDEN => ['version' => 1, 'required_fields' => ['recognition_id', 'reason'], 'description' => 'Reconocimiento ocultado del muro por moderación, con motivo (RN-REC-03)'],
        self::FEEDBACK_GIVEN => ['version' => 1, 'required_fields' => ['feedback_id', 'about_employment_id', 'visibility'], 'description' => 'Se dio feedback (FBK-3); el contenido no viaja en el evento'],
        self::TENANT_STATUS_CHANGED => [
            'version' => 1,
            'required_fields' => ['tenant_id', 'from_status', 'to_status', 'reason'],
            'description' => 'La organización cambió de estado desde la consola (suspensión, bloqueo, reactivación, baja)',
        ],
        self::TENANT_MODULE_CHANGED => [
            'version' => 1,
            'required_fields' => ['tenant_id', 'module_code', 'status'],
            'description' => 'Un módulo comercial se activó o se retiró en la organización',
        ],
        self::SUBSCRIPTION_CHANGED => [
            'version' => 1,
            'required_fields' => ['tenant_id', 'subscription_id', 'plan_code', 'status'],
            'description' => 'La suscripción de la organización cambió de plan, complementos, datos o estado',
        ],
        self::SAAS_INVOICE_ISSUE_REQUESTED => [
            'version' => 1,
            'required_fields' => ['invoice_id'],
            'description' => 'Se pidió emitir un comprobante del SaaS: se envía al proveedor de facturación electrónica (OSE o PSE)',
        ],
        self::SAAS_BILLING_NOTICE => [
            'version' => 1,
            'required_fields' => ['invoice_id', 'kind', 'number', 'total', 'currency', 'due_on'],
            'description' => 'Aviso del estado de cuenta a la organización: comprobante emitido, vence pronto o vencido',
        ],
        self::LEGAL_PARAMETERS_PUBLISHED => [
            'version' => 1,
            'required_fields' => ['publication_id', 'title', 'legal_source', 'valid_from', 'codes'],
            'description' => 'Se publicó una actualización de parámetros legales del país: aviso a Payroll y Administrador con la norma y la fecha',
        ],
        self::LIMIT_WARNING => [
            'version' => 1,
            'required_fields' => ['metric', 'current', 'limit', 'percent'],
            'description' => 'El consumo de una métrica del plan llegó al porcentaje de aviso (limites.porcentaje_alerta)',
        ],
        self::LIMIT_REACHED => [
            'version' => 1,
            'required_fields' => ['metric', 'current', 'limit', 'percent'],
            'description' => 'El consumo de una métrica llegó al tope del plan: se bloquean nuevas altas o subidas',
        ],
        self::COMPANY_CREATED => [
            'version' => 1,
            'required_fields' => ['legal_entity_id', 'country_code'],
            'description' => 'Empresa (razón social) creada en el grupo',
        ],
        self::COMPANY_ARCHIVED => [
            'version' => 1,
            'required_fields' => ['legal_entity_id'],
            'description' => 'Empresa archivada: deja de aceptar altas',
        ],
        self::ORG_UNIT_CREATED => [
            'version' => 1,
            'required_fields' => ['org_unit_id', 'parent_id', 'effective_on'],
            'description' => 'Unidad organizativa creada (rige desde effective_on)',
        ],
        self::ORG_UNIT_MOVED => [
            'version' => 1,
            'required_fields' => ['org_unit_id', 'from_parent_id', 'to_parent_id', 'effective_on'],
            'description' => 'Unidad movida a otra superior desde una fecha; organigrama y alcances se recalculan ese día',
        ],
        self::ORG_UNIT_MANAGER_CHANGED => [
            'version' => 1,
            'required_fields' => ['org_unit_id', 'from_position_id', 'to_position_id', 'effective_on'],
            'description' => 'Cambió el responsable de la unidad desde una fecha (RN-ORG-03)',
        ],
        self::ORG_UNIT_ARCHIVED => [
            'version' => 1,
            'required_fields' => ['org_unit_id', 'effective_on'],
            'description' => 'Unidad archivada: sin posiciones activas ni subunidades (RN-ORG-01)',
        ],
        self::POSITION_APPROVED => [
            'version' => 1,
            'required_fields' => ['position_id', 'effective_on'],
            'description' => 'Posición aprobada (ME-03)',
        ],
        self::POSITION_OPENED => [
            'version' => 1,
            'required_fields' => ['position_id', 'effective_on'],
            'description' => 'Reclutamiento abierto sobre la posición',
        ],
        self::POSITION_FILLED => [
            'version' => 1,
            'required_fields' => ['position_id', 'occupied_seats', 'effective_on'],
            'description' => 'La posición quedó ocupada según sus asignaciones vigentes (POS-2)',
        ],
        self::POSITION_VACATED => [
            'version' => 1,
            'required_fields' => ['position_id', 'occupied_seats', 'effective_on'],
            'description' => 'La posición quedó vacante: cese, traslado o reclutamiento cancelado (RN-POS-04)',
        ],
        self::POSITION_FROZEN => [
            'version' => 1,
            'required_fields' => ['position_id', 'reason', 'effective_on'],
            'description' => 'Posición congelada: no admite vacantes ni ocupantes (RN-POS-03)',
        ],
        self::POSITION_UNFROZEN => [
            'version' => 1,
            'required_fields' => ['position_id', 'effective_on'],
            'description' => 'Posición descongelada: vuelve a estar vacante',
        ],
        self::POSITION_CLOSED => [
            'version' => 1,
            'required_fields' => ['position_id', 'reason', 'effective_on'],
            'description' => 'Posición rechazada o cerrada; libera presupuesto (RN-POS-06)',
        ],
        self::POSITION_REQUESTED => [
            'version' => 1,
            'required_fields' => ['position_request_id', 'org_unit_id', 'job_profile_id', 'quantity', 'over_budget', 'approval_request_id'],
            'description' => 'Solicitud de posición enviada al flujo de aprobación; over_budget si supera el presupuesto de la unidad (RN-POS-05)',
        ],
        self::POSITION_REQUEST_APPROVED => [
            'version' => 1,
            'required_fields' => ['position_request_id', 'org_unit_id', 'quantity'],
            'description' => 'Solicitud de posición aprobada: sus posiciones quedaron en «aprobada» (ME-04)',
        ],
        self::POSITION_REQUEST_REJECTED => [
            'version' => 1,
            'required_fields' => ['position_request_id', 'reason'],
            'description' => 'Solicitud de posición rechazada con motivo (ME-04)',
        ],
        self::POSITION_REQUEST_CANCELLED => [
            'version' => 1,
            'required_fields' => ['position_request_id'],
            'description' => 'Solicitud de posición cancelada por el solicitante (ME-04)',
        ],
        self::ABSENCE_REQUESTED => [
            'version' => 1,
            'required_fields' => ['absence_request_id', 'employment_id', 'absence_type_id', 'starts_on', 'ends_on', 'affects_attendance', 'status'],
            'description' => 'Ausencia enviada: en aprobación o pendiente de sustento (RN-AUS-01)',
        ],
        self::ABSENCE_APPROVED => [
            'version' => 1,
            'required_fields' => ['absence_request_id', 'employment_id', 'absence_type_id', 'starts_on', 'ends_on', 'affects_attendance', 'status'],
            'description' => 'Ausencia aprobada por el flujo o registrada por RRHH: ocupa calendario y asistencia',
        ],
        self::ABSENCE_REJECTED => [
            'version' => 1,
            'required_fields' => ['absence_request_id', 'employment_id', 'absence_type_id', 'starts_on', 'ends_on', 'affects_attendance', 'status'],
            'description' => 'Ausencia rechazada por el flujo o vencida sin sustento',
        ],
        self::ABSENCE_CANCELLED => [
            'version' => 1,
            'required_fields' => ['absence_request_id', 'employment_id', 'absence_type_id', 'starts_on', 'ends_on', 'affects_attendance', 'status'],
            'description' => 'Ausencia cancelada antes de su inicio: revierte sus efectos',
        ],
        self::ABSENCE_STARTED => [
            'version' => 1,
            'required_fields' => ['absence_request_id', 'employment_id', 'absence_type_id', 'starts_on', 'ends_on', 'affects_attendance', 'status'],
            'description' => 'La ausencia aprobada empezó (en curso)',
        ],
        self::ABSENCE_ENDED => [
            'version' => 1,
            'required_fields' => ['absence_request_id', 'employment_id', 'absence_type_id', 'starts_on', 'ends_on', 'affects_attendance', 'status'],
            'description' => 'La ausencia terminó (finalizada); cierra su efecto en planilla',
        ],
        self::ABSENCE_SUBSIDY_STARTED => [
            'version' => 1,
            'required_fields' => ['subsidy_case_id', 'absence_request_id', 'employment_id', 'kind', 'subsidized_days'],
            'description' => 'Un descanso aprobado tiene días de subsidio: se abre su expediente de reembolso (AUS-3)',
        ],
        self::JOB_PROFILE_CREATED => [
            'version' => 1,
            'required_fields' => ['job_profile_id', 'version'],
            'description' => 'Puesto de catálogo creado (ORG-5)',
        ],
        self::JOB_PROFILE_UPDATED => [
            'version' => 1,
            'required_fields' => ['job_profile_id', 'version', 'description_changed'],
            'description' => 'Puesto de catálogo actualizado; version es la de su descripción vigente (ORG-5)',
        ],
        self::USER_INVITED => [
            'version' => 1,
            'required_fields' => ['user_id', 'user_token_id', 'token_enc', 'expires_at'],
            'description' => 'Invitación emitida o reenviada (token cifrado, nunca en claro)',
        ],
        self::USER_MESSAGE_CODE_ISSUED => [
            'version' => 1,
            'required_fields' => ['user_id', 'purpose', 'channel', 'code_enc', 'minutes'],
            'description' => 'Código de un solo uso para ingresar o activar la cuenta sin correo (cifrado, nunca en claro)',
        ],
        self::USER_ACTIVATED => [
            'version' => 1,
            'required_fields' => ['user_id'],
            'description' => 'Cuenta activada o reactivada',
        ],
        self::USER_SUSPENDED => [
            'version' => 1,
            'required_fields' => ['user_id', 'reason'],
            'description' => 'Cuenta bloqueada; sesiones cerradas',
        ],
        self::DOCUMENT_UPLOADED => [
            'version' => 1,
            'required_fields' => ['stored_file_id', 'original_name', 'mime_type'],
            'description' => 'Documento almacenado en repositorio',
        ],
        self::DOCUMENT_APPROVED => ['version' => 1, 'required_fields' => ['document_id', 'category_id'], 'description' => 'Un documento entregado por el colaborador fue aprobado en la revisión (ME-12)'],
        self::DOCUMENT_REJECTED => ['version' => 1, 'required_fields' => ['document_id', 'category_id', 'reason'], 'description' => 'Un documento entregado fue rechazado con motivo: se avisa a quien lo subió (ME-12)'],
        self::DOCUMENT_ARCHIVED => ['version' => 1, 'required_fields' => ['document_id', 'category_id'], 'description' => 'Un documento del legajo se archivó (sigue consultable; no se borra)'],
        self::DOCUMENT_EXPIRING => ['version' => 1, 'required_fields' => ['document_id', 'category_id', 'expires_on', 'days_left'], 'description' => 'Un documento vence dentro de la anticipación de su tipo: aviso al responsable y al titular (RN-DOC-09)'],
        self::DOCUMENT_EXPIRED => ['version' => 1, 'required_fields' => ['document_id', 'category_id', 'expires_on'], 'description' => 'Un documento llegó a su fecha de vencimiento y pasó a Vencido (RN-DOC-09)'],
        self::DOCUMENT_REQUESTED => ['version' => 1, 'required_fields' => ['document_request_id', 'category_id', 'employment_id'], 'description' => 'RRHH pidió un documento a un colaborador con fecha límite (DOC-3): se le avisa para que lo entregue desde el portal'],
        self::DOCUMENT_GENERATION_STARTED => ['version' => 1, 'required_fields' => ['batch_id', 'template_id'], 'description' => 'Se pidió generar documentos para varias personas: el lote se procesa en segundo plano con su avance (DOC-5)'],
        self::PAYROLL_RUN_REQUESTED => ['version' => 1, 'required_fields' => ['payroll_run_id'], 'description' => 'Se pidió calcular un periodo de planilla en segundo plano o reanudar una corrida (NOM-8)'],
        self::REPORT_RUN_REQUESTED => ['version' => 1, 'required_fields' => ['run_id'], 'description' => 'Ejecución de reporte en segundo plano (RPT-2 · RN-RPT-07)'],
        self::EXPORT_REQUESTED => ['version' => 1, 'required_fields' => ['export_id', 'resource'], 'description' => 'Se pidió una exportación que pasa el umbral de segundo plano: se genera fuera de la solicitud y se avisa con enlace (UI-11)'],
        self::DOCUMENT_GENERATED => ['version' => 1, 'required_fields' => ['document_id', 'category_id', 'template_version_id'], 'description' => 'Se generó un documento PDF desde una plantilla y entró al legajo con la versión de la plantilla con que se emitió (DOC-5 · RN-DOC-11)'],
        self::SIGNATURE_SENT => ['version' => 1, 'required_fields' => ['signature_request_id', 'user_ids'], 'description' => 'Documento enviado a firma (o recordatorio): avisa a los firmantes de turno (DOC-6)'],
        self::SIGNATURE_DECLINED => ['version' => 1, 'required_fields' => ['signature_request_id', 'reason'], 'description' => 'Un firmante rechazó la firma con su motivo; la solicitud termina (DOC-6)'],
        self::PAYROLL_CONCEPT_CREATED => ['version' => 1, 'required_fields' => ['payroll_concept_id', 'code'], 'description' => 'Se creó un concepto de planilla propio de la organización (CPT-1)'],
        self::PAYROLL_CONCEPT_VERSION_PUBLISHED => ['version' => 1, 'required_fields' => ['payroll_concept_id', 'code', 'version_id', 'valid_from'], 'description' => 'Se publicó una versión de un concepto con su vigencia; los periodos anteriores siguen con la versión de su fecha (CPT-2 · RN-CPT-01)'],
        self::PAYROLL_CONCEPT_ARCHIVED => ['version' => 1, 'required_fields' => ['payroll_concept_id', 'code'], 'description' => 'Se retiró un concepto: deja de usarse en los cálculos y su historia se conserva (RN-CPT-02)'],
        self::SIGNATURE_COMPLETED => [
            'version' => 1,
            'required_fields' => ['signature_request_id', 'completed_at'],
            'description' => 'Solicitud de firma completada',
        ],
        self::ALERT_RAISED => ['version' => 1, 'required_fields' => ['alert_id', 'rule_key', 'severity', 'subject_type'], 'description' => 'Alerta explicada levantada por el motor (ALE-1); el detalle y los registros se leen con los permisos de cada usuario'],
        self::ALERT_RESOLVED => ['version' => 1, 'required_fields' => ['alert_id', 'rule_key', 'automatic'], 'description' => 'Alerta resuelta por una persona o porque su causa desapareció (RN-ALE-03)'],
        self::ALERT_DISMISSED => ['version' => 1, 'required_fields' => ['alert_id', 'rule_key'], 'description' => 'Alerta descartada con motivo (ALE-3); el motivo no viaja en el evento'],
        self::API_CREDENTIAL_CREATED => ['version' => 1, 'required_fields' => ['api_token_id', 'kind', 'created_by'], 'description' => 'Token de API creado (API-1); el secreto nunca viaja en el evento'],
        self::API_CREDENTIAL_REVOKED => ['version' => 1, 'required_fields' => ['api_token_id', 'kind'], 'description' => 'Token de API revocado (API-1)'],
        self::WEBHOOK_DELIVERY_FAILED => ['version' => 1, 'required_fields' => ['webhook_delivery_id', 'webhook_endpoint_id', 'event_type', 'attempts'], 'description' => 'Entrega de webhook agotada tras todos sus intentos (API-4, RN-API-05)'],
    ];

    /**
     * @return array<string, array{version: int, required_fields: array<int, string>, description: string}>
     */
    public static function all(): array
    {
        return self::$catalog;
    }

    public static function exists(string $eventType): bool
    {
        return isset(self::$catalog[$eventType]);
    }

    /**
     * @return array{version: int, required_fields: array<int, string>, description: string}|null
     */
    public static function getSchema(string $eventType): ?array
    {
        return self::$catalog[$eventType] ?? null;
    }

    /**
     * Valida que el payload cumpla con los campos obligatorios del catálogo versionado.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function validatePayload(string $eventType, array $payload): void
    {
        $schema = self::getSchema($eventType);

        if ($schema === null) {
            throw new InvalidArgumentException("Evento '{$eventType}' no está registrado en el catálogo de eventos de dominio.");
        }

        foreach ($schema['required_fields'] as $field) {
            if (! array_key_exists($field, $payload)) {
                throw new InvalidArgumentException("Payload de evento '{$eventType}' (v{$schema['version']}) carece del campo obligatorio '{$field}'.");
            }
        }
    }
}
