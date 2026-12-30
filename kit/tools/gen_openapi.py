#!/usr/bin/env python3
"""Genera kit/api/openapi.yaml y la tabla de endpoints de kit/docs/08-api.md.

Uso:  python3 kit/tools/gen_openapi.py          (desde la raíz del kit o del repositorio)
      python3 kit/tools/gen_openapi.py --check  (solo valida el archivo existente)

La lista RES es la fuente: un recurso por línea. Para añadir un recurso se agrega
una entrada y se vuelve a ejecutar; no se edita openapi.yaml a mano.

Mini-lenguaje de campos: nombre:tipo  con tipo en
  s texto · i entero · n decimal · b booleano · d fecha · dt fecha-hora · id identificador
  m dinero (objeto Money) · j objeto libre · a lista de textos · e(a|b|c) enumeración
Un «?» al final del nombre marca el campo como opcional/nulo. Un «!» lo marca como
sensible (requiere permiso por campo; se omite de la respuesta si el usuario no lo tiene).
"""
import re
import sys
from pathlib import Path

import yaml

KIT = Path(__file__).resolve().parents[1]
OUT = KIT / "api" / "openapi.yaml"
DOC = KIT / "docs" / "08-api.md"

PHASES = {
    0: "Cimientos", 1: "Core HR", 2: "Tiempo", 3: "Nómina Perú", 4: "Talento",
    5: "Desarrollo y compensación", 6: "Experiencia", 7: "Operación y cumplimiento",
    8: "Inteligencia", 9: "Ecosistema y expansión",
}

EPICS = {
    "SEG": "Identidad, roles y permisos", "SAS": "Consola SaaS", "TEN": "Organización (tenant)",
    "AUD": "Auditoría", "WFL": "Aprobaciones y workflows", "NOT": "Notificaciones",
    "CFG": "Configuración y campos personalizados", "PLT": "Plataforma técnica", "WEB": "Sitio comercial",
    "ORG": "Estructura organizacional", "POS": "Posiciones y headcount", "COL": "Colaboradores",
    "HIS": "Historia con vigencia", "CON": "Contratos y adendas", "DOC": "Documentos y firma",
    "ESS": "Portal del colaborador", "MSS": "Portal del manager", "IMP": "Importador y puesta en marcha", "AYU": "Centro de ayuda",
    "ASI": "Asistencia y marcación", "TUR": "Horarios y turnos", "VAC": "Vacaciones",
    "AUS": "Ausencias y permisos", "BHO": "Horas extra y bolsa de horas", "TSH": "Hojas de tiempo",
    "NOM": "Motor de nómina", "CPT": "Conceptos y fórmulas", "PAR": "Parámetros legales",
    "PER": "Periodos de planilla", "BOL": "Boletas", "BSO": "Beneficios sociales",
    "PRE": "Préstamos y adelantos", "DEC": "Declaraciones y archivos", "PRV": "Provisiones y asientos",
    "LIQ": "Liquidaciones", "LOC": "Locadores",
    "ATS": "Reclutamiento", "ENT": "Entrevistas y ofertas", "ONB": "Onboarding", "OFF": "Offboarding",
    "DES": "Desempeño", "OKR": "Objetivos", "CMP": "Competencias y habilidades", "FBK": "1:1 y feedback",
    "LMS": "Aprendizaje", "CAR": "Carrera y sucesión", "COM": "Compensaciones", "BNF": "Beneficios",
    "ENC": "Encuestas y clima", "REC": "Reconocimientos", "CIN": "Comunicación interna", "HSD": "Mesa de ayuda",
    "SST": "Seguridad y salud", "DEN": "Denuncias y hostigamiento", "DIS": "Casos disciplinarios",
    "ACT": "Activos y EPP", "GAS": "Gastos y viáticos", "CUM": "Cumplimiento Perú", "PRI": "Privacidad",
    "SIN": "Sindicatos y convenios",
    "ANA": "People analytics", "RPT": "Reportes", "ALE": "Alertas", "IAR": "Asistente de IA",
    "API": "API pública y webhooks", "INT": "Integraciones", "WHA": "WhatsApp", "PAI": "Paquetes de país",
    "WLB": "Marca blanca", "EST": "Modo estudio contable",
}

# (épica, fase, permiso-base, ruta, Esquema, campos, operaciones LCRUD, acciones)
RES = [
    # ---------- Fase 0 ----------
    ("SAS", 0, "platform.tenants", "/platform/tenants", "Tenant", "name:s slug:s country:s currency:s timezone:s locale:s status:e(trial|active|grace_period|suspended|blocked|cancelled|deleted) trial_ends_on?:d contact_name?:s contact_email?:s contact_phone?:s suspension_reason?:s cancelled_at?:dt retention_until?:d beta_groups:a", "LCRU", "suspend reactivate cancel"),
    ("SAS", 0, "platform.plans", "/platform/plans", "Plan", "code:s name:s description?:s billing_cycle:e(monthly|annual) price?:m trial_days?:i is_public:b status:e(draft|active|inactive) revision:i superseded_by_plan_id?:id duplicated_from_plan_id?:id modules:a limits:ao features:a subscribers:i allowed_actions:a", "LCRU", "duplicate activate retire"),
    ("SAS", 0, "platform.plans", "/platform/addons", "Addon", "code:s name:s kind:e(module|limit|feature|service) web_product_code?:s modules:a limit_code?:s limit_increment?:s price?:m billing_cycle:e(monthly|annual|one_time) status:e(active|inactive) allowed_actions:a", "LRU", "activate retire"),
    ("SAS", 0, "platform.subscriptions", "/platform/subscriptions", "Subscription", "tenant_id:id tenant?:j plan_id:id plan?:j status:e(trialing|active|past_due|suspended|cancelled|expired) billing_cycle:e(monthly|annual) price?:m starts_on:d ends_on?:d trial_ends_on?:d expired_at?:dt cancelled_at?:dt cancel_reason?:s addons:ao allowed_actions:a", "LCRU", "change-plan suspend reactivate"),
    ("SAS", 0, "platform.feature_flags", "/platform/feature-flags", "FeatureFlag", "code:s name:s description?:s default_enabled:b is_beta:b status:e(active|archived) rules:ao overrides:i allowed_actions:a", "LCRU", ""),
    # SAS-8 · Sesión de soporte con suplantación (RN-SAS-08): motivo, usuario, vencimiento propio y enlace de un solo uso (entry_url solo al crearla).
    ("SAS", 0, "platform.support_sessions", "/platform/support-sessions", "SupportSession", "tenant_id:id tenant?:j agent?:j target_user_id:id target_user?:j reason:s ticket_reference?:s status:e(pending|active|ended|expired) allow_sensitive:b expires_at:dt started_at?:dt ended_at?:dt entry_url?:s actions?:ao allowed_actions:a", "LCR", "end"),
    ("WEB", 0, "platform.web_products", "/platform/web-products", "WebProduct", "code:s name:s acronym:s slug:s tagline?:s module_codes:a is_suite:b sort_order:i status:e(draft|published|hidden)", "LRU", "publish hide"),
    ("WEB", 0, "platform.web_leads", "/platform/web-leads", "WebLead", "kind:e(demo|waitlist|partner|contact|newsletter|calculator|signup) full_name?:s email:s phone?:s company_name?:s ruc?:s product_code?:s module_code?:s source_page?:s utm?:j status:e(new|contacted|qualified|converted|discarded) assigned_platform_user_id?:id notes?:s notified_at?:dt", "LRU", "assign convert discard"),
    ("WEB", 0, "platform.web_demo_bookings", "/platform/web-demo-bookings", "WebDemoBooking", "web_lead_id:id starts_at:dt ends_at:dt channel:e(video|phone) host_platform_user_id?:id meeting_url?:s status:e(scheduled|rescheduled|cancelled|done|no_show)", "LRU", "cancel complete"),
    ("WEB", 0, "platform.web_complaints", "/platform/web-complaints", "WebComplaint", "code:s kind:e(claim|complaint) consumer_name:s consumer_doc_type?:e(dni|ce|passport|ruc) consumer_doc?:s consumer_email:s consumer_phone?:s consumer_address?:s is_minor?:b guardian_name?:s good_type:e(product|service) good_description?:s claimed_amount?:m detail:s request:s status:e(received|in_review|answered|closed) answer?:s answered_at?:dt due_on?:d closed_at?:dt", "LR", "answer close"),
    ("SEG", 0, "identity.users", "/users", "User", "person_id?:id login?:s display_name:s email?:s document_type?:e(dni|ce|passport|ptp|cpp|other) document_number?:s phone?:s document_number_masked?:s phone_masked?:s status:e(invited|active|locked|alumni|disabled) mfa_enabled:b role_ids:a role_assignments?:ao last_login_at?:dt", "LCRU", "invite suspend reactivate reset-mfa reset-password"),
    ("SEG", 0, "identity.roles", "/roles", "Role", "name:s system:b mfa_required?:b permissions:a field_permissions:a scope:e(organization|legal_entity|site|unit|team|assigned|self) scope_breakdown?:j", "LCRUD", "duplicate"),
    # API-1 · El secreto (token) viaja solo en la respuesta de creación; después, solo el prefijo visible. needs_review: RN-API-08.
    ("SEG", 0, "identity.api_tokens", "/api-tokens", "ApiToken", "name:s kind:e(service|personal|mcp) scopes:a token_prefix:s token?:s ip_allowlist?:a rate_limit_per_minute?:i expires_at?:dt last_used_at?:dt revoked_at?:dt owner_user_id?:id owner_name?:s needs_review:b review_reasons?:a status:e(active|revoked|expired) created_at?:dt mcp_url?:s", "LCR", "revoke"),
    ("AUD", 0, "audit.logs", "/audit-logs", "AuditLog", "actor_id?:id action:s entity:s entity_id:s before?:j after?:j ip?:s occurred_at:dt sensitive:b", "LR", ""),
    ("AUD", 0, "audit.sensitive_access", "/sensitive-access-logs", "SensitiveAccessLog", "actor_id:id actor_name?:s entity:s entity_id:s fields:a category?:s channel?:s purpose?:s occurred_at:dt", "L", ""),
    ("AUD", 0, "audit.activity", "/activity-events", "ActivityEvent", "user_id?:id user_name?:s activity:s subject_type?:s subject_id?:s metadata?:j occurred_at:dt", "L", ""),
    ("AUD", 0, "audit.logs", "/audit-integrity-checks", "AuditIntegrityCheck", "status:e(ok|failed) checked_rows:i archived_rows:i unchained_rows:i first_seq?:i last_seq?:i issues:ao started_at:dt finished_at?:dt", "L", ""),
    ("AUD", 0, "audit.logs", "/audit-archives", "AuditArchive", "period_month:d from_seq?:i to_seq?:i row_count:i sha256:s size_bytes?:i archived_at:dt purge_after:d purged_at?:dt available:b", "LR", ""),
    ("WFL", 0, "workflow.approval_flows", "/approval-flows", "ApprovalFlow", "name:s subject_type:s steps:j conditions:j status:e(draft|published|retired) version:i has_draft?:b allowed_actions?:a", "LCRU", "publish retire"),
    ("WFL", 0, "workflow.approval_requests", "/approval-requests", "ApprovalRequest", "subject_type:s subject_id:id flow_id:id flow_name?:s current_step:i current_step_name?:s levels?:i status:e(pending|approved|rejected|cancelled|expired) escalated?:b due_at?:dt started_by_user_id?:id requester_name?:s employment_id?:id employee_name?:s tasks?:ao can_decide?:b bulk_safe?:b finished_at?:dt", "LR", "approve reject delegate"),
    ("WFL", 0, "workflow.workflows", "/workflows", "Workflow", "name:s trigger_event:s conditions:j actions:ao status:e(draft|active|paused|retired) allowed_actions:a last_run_at?:dt next_run_at?:dt owner_user_id?:id owner_name?:s failing:b failing_since?:dt managed_by_flow?:id stats:j version:i", "LCRU", "activate pause retire"),
    ("WFL", 0, "workflow.runs", "/workflow-runs", "WorkflowRun", "workflow_id:id workflow_name?:s trigger_event_id?:id event_type?:s status:e(running|succeeded|failed|skipped|queued|waiting|cancelled) attempts:i next_retry_at?:dt actions:ao payload:j conditions:ao path:ao resume_at?:dt allowed_actions:a started_at:dt finished_at?:dt error?:s", "LR", "retry cancel"),
    # WFL-6 · Constructor visual: el borrador se guarda con PATCH; publicar, pausar, reanudar y retirar son acciones.
    ("WFL", 0, "workflow.workflows", "/visual-flows", "VisualFlow", "name:s description?:s graph:j issues:ao status:e(draft|active|paused|retired) version:i has_draft:b published_at?:dt workflow_id?:id allowed_actions:a created_at:dt updated_at:dt", "LCRU", "activate pause retire"),
    ("WFL", 0, "workflow.tasks", "/tasks", "Task", "title:s description?:s assignee_user_id?:id assignee_role_id?:id assignee_name?:s created_by_name?:s due_on?:d priority:e(low|normal|high|urgent) status:e(pending|in_progress|done|cancelled) overdue?:b related_type?:s related_id?:id completed_at?:dt allowed_actions?:a custom_fields?:j", "LCRU", "complete cancel"),
    ("NOT", 0, "notifications.templates", "/notification-templates", "NotificationTemplate", "key:s channel:e(in_app|email|push|whatsapp|sms) locale:s subject?:s body:s variables?:a mandatory?:b customized?:b default_subject?:s default_body?:s approval_status?:e(not_required|draft|pending|approved|rejected) rejection_reason?:s approval_decided_at?:dt", "LCRU", ""),
    ("CFG", 0, "settings.custom_fields", "/custom-fields", "CustomField", "entity:s key:s label:s type:e(text|number|date|select|multiselect|checkbox|user|file|url|currency|percent) options?:a required:b sensitive:b permission?:s section?:s sort_order?:i values_count?:i", "LCRUD", ""),
    ("CFG", 0, "settings.exchange_rates", "/exchange-rates", "ExchangeRate", "from_currency:s to_currency:s rate:s valid_on:d source:s", "LC", ""),
    ("CFG", 0, "settings.saved_views", "/saved-views", "SavedView", "resource:s name:s filters:j columns:a sort:s shared:b mine:b", "LCRUD", ""),
    # ---------- Fase 1 ----------
    ("ORG", 1, "org.legal_entities", "/legal-entities", "LegalEntity", "name:s trade_name?:s tax_id:s country:s currency:s timezone:s locale?:s payroll_regime:s tax_regime?:s economic_activity_code?:s address?:s district_code?:s legal_representative_name?:s has_logo?:b status:e(active|archived) custom_fields?:j", "LCRU", "archive restore"),
    ("ORG", 1, "org.sites", "/sites", "Site", "legal_entity_id?:id code:s name:s kind:e(headquarters|branch|plant|store|site|remote) address?:s district_code?:s country?:s latitude?:n longitude?:n geofence_radius_m?:i timezone?:s effective_timezone?:s holiday_calendar_id?:id establishment_code?:s risk_site:b status:e(active|archived) allowed_actions?:a version?:i", "LCRU", "archive restore"),
    ("ORG", 1, "org.units", "/org-units", "OrgUnit", "code:s name:s type_id:id type_name?:s legal_entity_id?:id parent_id?:id parent_name?:s head_position_id?:id head_position_title?:s head_person_name?:s cost_center_id?:id cost_center_name?:s path?:s depth?:i children_count?:i valid_from?:d valid_to?:d effective_from?:d reason?:s scheduled_change?:j as_of?:d status:e(active|archived)", "LCRU", "archive restore move"),
    ("ORG", 1, "org.cost_centers", "/cost-centers", "CostCenter", "code:s name:s legal_entity_id?:id parent_id?:id path?:a accounting_code?:s opened_on?:d closed_on?:d status:e(active|closed|archived) allowed_actions?:a version?:i", "LCRU", "archive restore"),
    ("ORG", 1, "org.job_profiles", "/job-profiles", "JobProfile", "code:s name:s job_family_id?:id job_level_id?:id job_category_id?:id mission?:s functions?:s requirements?:s occupation_code?:s risk_job:b trust_classification:e(none|trust|management) category_pending?:b positions_count?:i current_version?:i status:e(active|archived) allowed_actions?:a version?:i", "LCRU", "archive restore"),
    ("ORG", 1, "org.job_profiles", "/job-families", "JobFamily", "code:s name:s description?:s profiles_count?:i status:e(active|archived) allowed_actions?:a version?:i", "LCRU", "archive restore"),
    ("ORG", 1, "org.job_profiles", "/job-levels", "JobLevel", "code:s name:s rank:i description?:s profiles_count?:i status:e(active|archived) allowed_actions?:a version?:i", "LCRU", "archive restore"),
    ("ORG", 1, "org.job_profiles", "/job-categories", "JobCategory", "code:s name:s rank?:i description?:s functions?:s responsibility_level?:s requirements?:s profiles_count?:i status:e(active|archived) allowed_actions?:a version?:i", "LCRU", "archive restore"),
    ("POS", 1, "org.positions", "/positions", "Position", "code:s title:s job_profile_id:id job_profile_name?:s legal_entity_id:id legal_entity_name?:s org_unit_id:id org_unit_name?:s site_id?:id site_name?:s cost_center_id?:id cost_center_name?:s reports_to_position_id?:id reports_to_title?:s effective_reports_to_position_id?:id salary_band_id?:id is_critical:b fte:n is_shared:b is_implicit?:b seats:i occupied_seats?:i occupants?:ao heads_units?:ao valid_from:d valid_to?:d status:e(proposed|approved|open|recruiting|filled|frozen|closed) position_request_id?:id budget!?:m allowed_actions?:a version?:i", "LCRU", "approve freeze unfreeze close"),
    ("POS", 1, "org.headcount_plans", "/headcount-plans", "HeadcountPlan", "name:s scenario:e(current|conservative|growth|custom) year:i status:e(draft|submitted|approved|closed) totals:j", "LCRU", "submit approve close"),
    # POS-5 · Escenarios: copian la dotación a una fecha y suman, congelan o quitan plazas sin tocar las reales (RN-POS-08); el costo solo con org.positions.budget.view.
    ("POS", 1, "org.headcount_plans", "/headcount-scenarios", "HeadcountScenario", "name:s kind:e(current|conservative|growth|custom) legal_entity_id?:id legal_entity_name?:s base_as_of:d assumptions?:j status:e(draft|in_review|approved|applied|archived) created_by_name?:s approved_by_name?:s approved_at?:dt applied_at?:dt applied_summary?:j totals?:j projected_cost!?:m lines?:ao allowed_actions?:a version?:i", "LCRU", ""),
    ("COL", 1, "people.people", "/people", "Person", "first_names:s paternal_surname:s maternal_surname?:s preferred_name?:s full_name?:s document_type:e(dni|ce|passport|ptp|cpp|other) document_country?:s document_number!?:s document_number_masked?:s birth_date!?:d sex!?:e(female|male|unspecified) nationality_code?:s marital_status!?:e(single|married|cohabiting|divorced|widowed) personal_email!?:s mobile_phone!?:s employments?:ao version?:i", "LCRU", "merge"),
    ("COL", 1, "people.employments", "/employments", "Employment", "person_id:id person_name?:s document_number_masked?:s legal_entity_id:id legal_entity_name?:s employee_code:s kind:e(employee|intern|apprentice) worker_category:e(executive|employee|worker) hire_date:d seniority_date?:d probation_ends_on?:d termination_date?:d status:e(pending|active|suspended|terminating|terminated|cancelled) rehire_of_employment_id?:id work_email?:s work_phone?:s work_phone_ext?:s job_profile_id?:id job_profile_name?:s position_id?:id position_title?:s org_unit_id?:id org_unit_name?:s site_id?:id site_name?:s cost_center_id?:id cost_center_name?:s manager_employment_id?:id manager_name?:s work_modality?:e(onsite|remote|hybrid) labor_regime_code?:s contract_type_id?:id contract_end_date?:d base_salary!?:m termination?:j other_employments?:ao custom_fields?:j allowed_actions?:a version?:i", "LCRU", "activate suspend terminate cancel-termination"),
    ("COL", 1, "people.dependents", "/employments/{employment_id}/dependents", "Dependent", "person_id?:id full_name:s relationship:e(spouse|partner|pregnant_partner|child|disabled_adult_child|parent|other) document_type?:e(dni|ce|passport|ptp|cpp|other) document_number!?:s document_number_masked?:s birth_date!?:d is_student?:b has_disability!?:b registered_on?:d deregistered_on?:d deregistration_reason?:s registry_status:e(pending|registered|deregistered) entitles_family_allowance:b has_proof:b missing_proof:b majority_alerted_on?:d version?:i", "LCRUD", ""),
    ("HIS", 1, "people.assignments", "/employments/{employment_id}/assignments", "Assignment", "job_profile_id:id job_profile_name?:s position_id?:id position_title?:s org_unit_id:id org_unit_name?:s site_id:id site_name?:s cost_center_id?:id cost_center_name?:s manager_employment_id?:id manager_name?:s work_modality:e(onsite|remote|hybrid) valid_from:d valid_to?:d reason?:s kind?:e(hire|promotion|transfer|manager_change|cost_center_change|data_correction) personnel_action_id?:id", "LR", ""),
    # HIS-3 · Compensación con vigencia: la historia se consulta aquí; los cambios entran por compensation-changes (con aprobación).
    ("HIS", 1, "people.compensations", "/employments/{employment_id}/compensations", "Compensation", "base_salary!:m pay_frequency:e(monthly|biweekly|weekly|daily|hourly) salary_basis:e(monthly|daily|hourly) is_integral_salary:b change_reason?:e(hire|merit|promotion|adjustment|legal|review_cycle|correction) components!?:ao valid_from:d valid_to?:d personnel_action_id?:id", "LR", ""),
    ("HIS", 1, "people.compensations", "/employments/{employment_id}/compensation-changes", "CompensationChange", "base_salary!:m pay_frequency:e(monthly|biweekly|weekly|daily|hourly) salary_basis?:e(monthly|daily|hourly) is_integral_salary?:b components!?:ao effective_on:d reason:e(merit|promotion|adjustment|legal|review_cycle|correction) notes?:s status:e(pending_approval|applied|rejected|cancelled) previous_salary!?:m band_position?:e(below|within|above|none) compensation_id?:id approval_request_id?:id decided_at?:dt decision_reason?:s requested_by_user_id?:id requested_by_name?:s", "LCR", "cancel"),
    ("CON", 1, "contracts.contract_types", "/contract-types", "ContractType", "code:s name:s country_code?:s category:e(indefinite|fixed_term|part_time|internship|other) modality_code?:s requires_end_date:b requires_objective_cause:b max_duration_parameter_code?:s trial_period_parameter_code?:s document_template_id?:id is_system:b max_duration?:j trial_period?:j", "LCRU", ""),
    ("CON", 1, "contracts.contracts", "/contracts", "Contract", "employment_id:id person_name?:s employee_code?:s legal_entity_id?:id legal_entity_name?:s contract_type_id:id contract_type_name?:s contract_type_category?:s number?:s starts_on:d ends_on?:d trial_period_ends_on?:d weekly_hours?:n work_modality:e(onsite|remote|hybrid) objective_cause?:s status:e(draft|pending_approval|pending_signature|signed|active|expired|terminated|superseded|cancelled) renewal_of_contract_id?:id renewed_by_contract_id?:id has_document?:b document_version?:i signature_origin?:e(physical_scan|electronic) signed_at?:dt approved_at?:dt accumulated_days?:i termination_reason?:s over_limit_reason?:s accumulation?:j warnings?:ao allowed_actions?:a version?:i", "LCRU", ""),
    ("CON", 1, "contracts.addenda", "/contract-addenda", "ContractAddendum", "contract_id:id employment_id?:id number?:s kind:e(salary|position|schedule|extension|modality|other) effective_on:d description:s changes?:j salary_change!?:m status:e(draft|pending_signature|active|cancelled) has_document?:b document_version?:i signed_at?:dt signature_origin?:e(physical_scan|electronic) applied_refs?:j cancellation_reason?:s allowed_actions?:a version?:i", "LCR", ""),
    # CON-6 · Teletrabajo (Ley 31572): solicitud con plazo legal de respuesta; el acuerdo se emite solo con su contenido mínimo (RN-CON-10).
    ("CON", 1, "contracts.remote_work", "/remote-work-agreements", "RemoteWorkAgreement", "employment_id:id person_name?:s employee_code?:s legal_entity_id?:id modality:e(total|partial) starts_on:d ends_on?:d work_place?:s schedule_description?:s disconnection_hours?:i supervision_mechanism?:s equipment_provided_by?:e(employer|worker|mixed) expense_compensation?:m requested_by:e(employee|employer) request_reason?:s requested_on?:d response_due_on?:d responded_on?:d due_soon?:b overdue?:b decision_reason?:s status:e(requested|approved|rejected|pending_signature|active|ended) missing_content?:a has_document?:b signed_at?:dt signature_origin?:e(physical_scan|electronic) end_reason?:s allowed_actions?:a version?:i", "LCRU", ""),
    # DOC-1 · DOC-2 · Legajo: el alta y la versión nueva van por multipart (EXTRA); el recurso lista, muestra y edita metadatos.
    ("DOC", 1, "documents.documents", "/documents", "Document", "category_id:id title:s description?:s employment_id?:id legal_entity_id?:id person_id?:id person_name?:s category_name?:s folder_id?:id folder_code?:s folder_name?:s classification:e(public|internal|confidential|restricted) status:e(draft|pending_approval|active|archived|expired|rejected|requested) issued_on?:d expires_on?:d expiring?:b days_to_expiry?:i visible_to_employee:b responsible_user_id?:id responsible_name?:s source:e(upload|generated|import|signature|system) managed_by?:s current_version?:i file_name?:s mime_type?:s size_bytes?:i archived_at?:dt archive_reason?:s version:i allowed_actions:a", "LRU", "archive restore"),
    # DOC-4 · Plantillas por tipo documental y empresa con versiones (active = publicada, inactive = retirada); generar es EXTRA (lote).
    ("DOC", 1, "documents.templates", "/document-templates", "DocumentTemplate", "code:s name:s description?:s kind:e(contract|amendment|certificate|letter|offer|policy|payslip|settlement|other) category_id?:id category_name?:s legal_entity_id?:id legal_entity_name?:s locale:s is_system:b status:e(draft|active|inactive) body:s variables:a page_settings?:j has_draft:b current_version?:i published_at?:dt versions?:ao allowed_actions:a version:i", "LCRU", "publish retire"),
    # DOC-5 · Lotes de generación de PDF en segundo plano: avance y resultado por persona (los omitidos con su motivo).
    ("DOC", 1, "documents.templates", "/document-generation-batches", "DocumentGenerationBatch", "template_id:id template_name?:s template_version:i status:e(queued|running|completed|completed_with_errors|failed) total:i generated:i failed:i items:ao requested_by_user_id?:id requested_by_name?:s started_at?:dt finished_at?:dt", "LR", ""),
    # DOC-3 · Solicitudes de documentos: se crean (una por persona) y se entregan por EXTRA; la revisión se decide en /approval-requests/{id}.
    ("DOC", 1, "documents.documents", "/document-requests", "DocumentRequest", "employment_id:id person_id?:id person_name?:s employee_code?:s category_id:id category_name?:s title:s instructions?:s due_on?:d overdue:b status:e(requested|submitted|approved|rejected|cancelled) document_id?:id rejection_reason?:s request_group_id?:id requested_by_user_id?:id requested_by_name?:s submitted_at?:dt reviewed_at?:dt cancellation_reason?:s approval_request_id?:id approval?:j allowed_actions:a version:i", "LR", ""),
    ("DOC", 1, "documents.signature_requests", "/signature-requests", "SignatureRequest", "document_id:id document_title?:s category_name?:s employment_id?:id subject_type?:s title:s signing_order:e(sequential|parallel) signature_kind:e(electronic|certificate) signature_level:e(simple|advanced|digital_certificate) status:e(draft|sent|viewed|in_progress|completed|declined|expired|cancelled) sent_at?:dt expires_at?:dt completed_at?:dt final_hash?:s cancellation_reason?:s has_certificate?:b signers:ao allowed_actions?:a my_turn?:b my_status?:s version?:i", "LCR", "send cancel remind"),
    ("ESS", 1, "people.change_requests", "/profile-change-requests", "ProfileChangeRequest", "person_id?:id person_name?:s changes:j applied_fields?:a pending_fields?:a status:e(pending|approved|rejected|cancelled) requested_by_user_id?:id requested_by_name?:s reviewed_at?:dt rejection_reason?:s allowed_actions?:a", "LCR", "approve reject cancel"),
    ("IMP", 1, "imports.imports", "/imports", "ImportJob", "entity:e(legal_entities|employees|contracts|vacation_balances|salaries|attendance|concepts|history|org_structure|dependents|positions|job_profiles|payroll_incidents) file_name?:s file_id?:id headers?:a mapping?:j suggested_mapping?:j suggested_profiles?:ao status:e(uploaded|mapped|validated|with_errors|importing|completed|failed|cancelled|reverted) total_rows?:i valid_rows?:i error_rows?:i imported_rows?:i created_rows?:i updated_rows?:i rejected_rows?:i batch_size?:i summary?:j error_message?:s created_by_user_id?:id created_by_name?:s started_at?:dt finished_at?:dt allowed_actions?:a", "LCR", "map validate execute cancel revert"),
    # AYU-1 · Ayuda del producto (uno por slug e idioma): publicar copia el borrador a una versión nueva e inmutable (RN-AYU-02); versions solo en el detalle.
    ("AYU", 1, "platform.help_articles", "/platform/help-articles", "HelpArticle", "slug:s locale:s title:s summary?:s body:s kind?:e(guide|screen|field|tour|release_note|faq) module_code:s roles:a screen_keys:a product_version:s version_number?:i has_unpublished_changes?:b published_at?:dt versions?:ao status:e(draft|published|archived)", "LCRU", "publish archive"),
    # AYU-4 · Artículos y políticas de la organización: audiencia (roles, empresas y sedes), responsable, versión y
    # revisión; publicar copia el borrador a una versión nueva; al vencer la revisión pasa a «por revisar» sin ocultarse.
    ("AYU", 1, "help.org_articles", "/help/org-articles", "HelpOrgArticle", "title:s category_id?:id body:s locale?:s audience:j owner_user_id:id owner_name?:s review_on?:d version:i status:e(draft|published|in_review|archived) has_unpublished_changes?:b review_due?:b published_at?:dt helpful_count?:i not_helpful_count?:i versions?:ao", "LCRU", "publish archive"),
    # ---------- Fase 2 ----------
    # ASI-1 · ASI-2 · Marcación inalterable (ME-13, estado derivado): crear es marcar uno mismo (web o app, hora del servidor); sin PATCH ni DELETE.
    ("ASI", 2, "time.attendance_days", "/attendance-days", "AttendanceDay", "employment_id:id person_name?:s employee_code?:s site_id?:id site_name?:s date:d scheduled:j scheduled_minutes?:i worked_minutes:i break_minutes?:i late_minutes:i early_leave_minutes?:i overtime_minutes:i overtime_tier1_minutes?:i overtime_tier2_minutes?:i night_minutes:i holiday_worked?:b rest_day_worked?:b is_exempt?:b first_in?:s last_out?:s absence_request_id?:id notes?:a is_locked:b computed_at?:dt punches?:ao counted_punch_ids?:a incidents?:ao corrections?:ao overtime?:ao allowed_actions?:a status:e(open|complete|incomplete|absent|justified|holiday|rest|leave)", "LR", "justify recalculate"),
    ("ASI", 2, "time.punches", "/time-punches", "TimePunch", "employment_id:id employee_name?:s employee_code?:s punched_at:dt local_date:d local_time:s timezone:s kind:e(in|out|break_start|break_end) method:e(web|app|qr|kiosk|pin|biometric|crew|api|import|manual|whatsapp) entry_type:e(original|correction|annulment) status:e(registered|with_incident|validated|replaced|duplicate) site_id?:id device_id?:id is_offline:b device_recorded_at?:dt client_id?:s corrects_punch_id?:id correction_reason?:s registered_by_user_id?:id observations:a is_duplicate:b source_ref?:s geofence_id?:id within_geofence?:b has_location?:b has_selfie?:b liveness_score?:n legal_entity_id?:id employer_name?:s employer_tax_id?:s registered_by_name?:s history?:ao", "LCR", ""),
    # ASI-4 · ASI-7 · Dispositivos autorizados de una sede; device_token solo viaja al crear o rotar la credencial (en base queda su hash).
    ("ASI", 2, "time.devices", "/punch-devices", "PunchDevice", "code:s name:s kind:e(biometric_clock|kiosk|tablet|mobile|qr_station|api) site_id?:id site_name?:s serial_number?:s timezone?:s connector:e(generic_csv|zk_attlog|api_json) integration_id?:id integration_name?:s integration_status?:s status:e(active|inactive|lost) last_sync_at?:dt token_rotated_at?:dt pending_unmatched?:i device_token?:s allowed_actions:a", "LCRU", "disable enable"),
    # ASI-2 · Redes desde las que se acepta la marcación web sin observación (por empresa o sede).
    ("ASI", 2, "time.devices", "/attendance-networks", "AttendanceNetwork", "name:s cidr:s legal_entity_id?:id site_id?:id is_active:b", "LCRU", ""),
    # ASI-3 · Geocercas de una sede o puntos de trabajo sin sede (los de una cuadrilla); archivar no cambia lo ya marcado.
    ("ASI", 2, "time.geofences", "/geofences", "Geofence", "site_id?:id site_name?:s name:s latitude:n longitude:n radius_m:i status:e(active|archived) allowed_actions:a", "LCRU", "archive restore"),
    # ASI-5 · Cuadrillas de campo: el supervisor marca a sus integrantes (con vigencia: una persona, una cuadrilla a la vez).
    ("ASI", 2, "time.crews", "/attendance-crews", "AttendanceCrew", "name:s supervisor_employment_id:id supervisor_name?:s site_id?:id site_name?:s geofence_id?:id geofence_name?:s status:e(active|archived) member_count:i members?:ao allowed_actions:a", "LCRU", "archive restore"),
    # TUR-1 · Jornadas y horarios (días del ciclo con minutos esperados; jornada semanal en texto decimal exacto).
    ("TUR", 2, "time.schedules", "/work-schedules", "WorkSchedule", "code:s name:s kind:e(fixed|flexible|rotating|shift_based|atypical) weekly_hours:s tolerance_minutes:i break_minutes:i break_is_paid:b flex_window_minutes?:i holiday_calendar_id?:id is_night:b cycle_days?:i days:ao working_days?:i status:e(active|archived) archived_at?:dt in_use?:b allowed_actions:a", "LCRU", "archive"),
    # TUR-3 · Catálogo de turnos por sede (el partido tiene dos tramos; el que cruza la medianoche se imputa al día de inicio).
    ("TUR", 2, "time.shifts", "/shifts", "Shift", "code:s name:s kind:e(morning|afternoon|night|split|rotating|custom) site_id?:id site_name?:s start_time:s end_time:s second_start_time?:s second_end_time?:s crosses_midnight:b break_minutes:i duration_minutes:i generates_night_hours:b color?:s status:e(active|archived) archived_at?:dt allowed_actions:a", "LCRU", "archive"),
    # TUR-5 · Patrones rotativos: plantillas de un ciclo de días (turno o descanso).
    ("TUR", 2, "time.shifts", "/shift-patterns", "ShiftPattern", "code:s name:s cycle_length:i days:ao status:e(active|archived) allowed_actions:a", "LCRU", "archive"),
    # TUR-4 · Turno de un trabajador en una fecha: borrador (planned) hasta publicar; publicado cambiado = changed (RN-TUR-04, RN-TUR-05).
    ("TUR", 2, "time.shift_assignments", "/shift-assignments", "ShiftAssignment", "employment_id:id date:d shift_id?:id shift_name?:s shift_code?:s color?:s start_time?:s end_time?:s segments:ao minutes:i is_rest_day:b site_id?:id shift_pattern_id?:id status:e(planned|published|changed|cancelled) notes?:s published_at?:dt changed_at?:dt allowed_actions:a", "LCRUD", "publish"),
    # TUR-2 · Política de tiempo de un nivel (organización, empresa, sede o unidad) con vigencia.
    ("TUR", 2, "time.schedules", "/time-policies", "TimePolicy", "name:s scope_level:e(organization|legal_entity|site|org_unit) legal_entity_id?:id legal_entity_name?:s site_id?:id site_name?:s org_unit_id?:id org_unit_name?:s tolerance_minutes?:i rounding_minutes?:i overtime_requires_approval:b overtime_compensation:e(pay|time_bank|choice) time_bank_expiry_days?:i night_start?:s night_end?:s min_overtime_minutes?:i allowed_punch_methods?:a require_geofence:b require_selfie:b offline_allowed:b work_schedule_id?:id work_schedule_name?:s limits_mode:e(warn|block) min_coverage?:i valid_from:d valid_to?:d status:e(active|archived) resolved_from?:s", "LCRU", "archive"),
    # TUR-6 · Intercambio de turno entre compañeros (proponer, aceptar, declinar y retirar en EXTRA; aprobar en el centro de aprobaciones).
    ("TUR", 2, "time.shift_assignments", "/shift-swap-requests", "ShiftSwapRequest", "requester_employment_id:id requester_name?:s counterpart_employment_id:id counterpart_name?:s requester_assignment_id:id counterpart_assignment_id?:id date?:d requester_shift?:j counterpart_shift?:j status:e(pending|accepted|approved|rejected|cancelled) reason?:s accepted_at?:dt decided_at?:dt decision_reason?:s approval_request_id?:id approval?:j allowed_actions:a", "LR", ""),
    ("TUR", 2, "time.holiday_calendars", "/holiday-calendars", "HolidayCalendar", "code?:s name:s country:s scope:j holidays:ao is_default?:b", "LCRU", ""),
    # VAC-2 · Saldo por relación laboral ({id} = relación): la lista trae el resumen por colaborador; el detalle, columnas, periodos y política.
    ("VAC", 2, "time.vacation_balances", "/vacation-balances", "VacationBalance", "employment_id:id employee_code?:s person_name?:s legal_entity_name?:s status?:s hire_date?:d available_days?:s accruing_days?:s overdue_periods?:i as_of?:d totals?:j accruing?:j advance_available?:s overdue_days?:s pending_validation?:b periods?:ao policy?:j", "LR", "adjust"),
    # VAC-1 · Políticas por empresa, régimen y categoría; las escrituras van por EXTRA con time.vacation_policies.update.
    ("VAC", 2, "time.vacation_policies", "/vacation-policies", "VacationPolicy", "code:s name:s legal_entity_id?:id legal_entity_name?:s labor_regime_code?:s job_category_id?:id job_category_name?:s status:e(active|archived) allowed_actions:a rules?:j legal?:j", "LR", ""),
    # VAC-3 · Solicitudes de vacaciones: aprobar y rechazar se deciden en /approval-requests/{id} (motor de aprobaciones).
    ("VAC", 2, "time.vacation_requests", "/vacation-requests", "VacationRequest", "employment_id:id person_id?:id person_name?:s employee_code?:s legal_entity_id?:id starts_on:d ends_on:d days:s calendar_days?:s advance_days?:s advance:b kind?:e(leave|advance|sale) channel?:e(portal|whatsapp) status:e(draft|pending|hr_review|approved|in_progress|taken|rejected|cancelled) notes?:s exception_reason?:s requested_by_user_id?:id requested_by_name?:s submitted_at?:dt decided_at?:dt decision_reason?:s cancelled_at?:dt cancellation_reason?:s started_at?:dt completed_at?:dt approval_request_id?:id approval?:j allowed_actions?:a version?:i", "LCRU", "submit cancel"),
    # VAC-5 · Rol anual de vacaciones por empresa y año; propuestas, confirmación y conversión van por EXTRA.
    ("VAC", 2, "time.vacation_requests", "/vacation-schedules", "VacationSchedule", "legal_entity_id:id year:i name:s status:e(open|closed) closed_at?:dt counts?:j allowed_actions:a", "LR", ""),
    # VAC-6 · Acuerdos de fraccionamiento, adelanto y venta de vacaciones (escrituras por EXTRA con time.vacation_balances.adjust).
    ("VAC", 2, "time.vacation_balances", "/vacation-agreements", "VacationAgreement", "employment_id:id person_name?:s kind:e(fractionation|advance|sale) status:e(draft|issued|active|cancelled) days?:s period_id?:id effective_on:d document_id?:id signed_at?:d payroll_concept_code?:s ledger_entry_id?:id notes?:s cancel_reason?:s allowed_actions:a", "LR", ""),
    ("AUS", 2, "time.absence_types", "/absence-types", "AbsenceType", "code:s name:s category:e(medical_leave|maternity|paternity|personal|bereavement|union|compensatory|remote_work|unpaid|suspension|other) country_code?:s is_system:b is_confidential:b legal_duration_parameter_code?:s legal_duration?:j rules:j effective_from?:d status:e(active|archived)", "LCRU", "archive"),
    # AUS-2 · Ausencias (ME-16): aprobar y rechazar los decide el flujo (centro de aprobaciones); RRHH registra con «register».
    ("AUS", 2, "time.absences", "/absences", "Absence", "employment_id:id person_id?:id person_name?:s employee_code?:s legal_entity_id?:id absence_type_id?:id absence_type_name?:s absence_type_category?:s is_confidential?:b unit?:e(days|hours) starts_on:d ends_on?:d start_time?:s end_time?:s days?:s hours?:s calendar_days?:s return_on?:d legal_extensions?:a required_documents?:ao employer_paid_days!?:s subsidized_days!?:s subsidy_status!?:s is_paid?:b affects_attendance?:b reason?:s medical_reason!?:s attachments?:ao medical_attachments!?:ao status:e(draft|pending|pending_document|approved|in_progress|completed|rejected|cancelled) registered_directly?:b document_required?:b document_due_on?:d has_document?:b exception_reason?:s requested_by_user_id?:id requested_by_name?:s submitted_at?:dt decided_at?:dt decision_reason?:s cancelled_at?:dt cancellation_reason?:s approval_request_id?:id approval?:j allowed_actions?:a version?:i", "LCRU", "submit cancel"),
    ("BHO", 2, "time.overtime_requests", "/overtime-requests", "OvertimeRequest", "employment_id:id person_name?:s date:d minutes:i compensation:e(pay|time_bank) reason:s status:e(pending|approved|rejected|cancelled) is_after_the_fact:b detected_minutes?:i requested_by_user_id?:id decided_at?:dt decision_reason?:s approval_request_id?:id approval?:j allowed_actions:a", "LCR", "approve reject cancel"),
    # BHO-3 · Libro de la bolsa de horas, de solo inserción: minutos con signo (abono +; uso, pago al vencer y reverso −). Los abonos,
    # usos y pagos los genera el sistema; crear es un ajuste manual con motivo (reason) que no deja el saldo bajo cero (422 insufficient_time_bank).
    ("BHO", 2, "time.time_bank", "/time-bank-movements", "TimeBankMovement", "employment_id:id date:d minutes:i kind:e(credit|debit|expiry|adjustment|payout|reversal) work_date?:d tier?:e(tier1|tier2|holiday|rest_day|night) expires_on?:d reason?:s source_type?:s source_id?:id created_by_user_id?:id", "LC", ""),
    # TSH-1 · Proyectos con tareas y miembros: solo los miembros vigentes de un proyecto activo le imputan tiempo (RN-TSH-02).
    ("TSH", 2, "time.projects", "/projects", "Project", "code:s name:s client_name?:s legal_entity_id?:id legal_entity_name?:s cost_center_id?:id cost_center_name?:s manager_employment_id?:id manager_name?:s starts_on?:d ends_on?:d budget_hours?:s billable:b status:e(planned|active|on_hold|closed) member_count:i task_count:i tasks?:ao members?:ao allowed_actions:a", "LCRU", "activate hold close"),
    # TSH-2 · TSH-3 · Hoja semanal (ME-18): crear abre la semana de period_start (lunes; copy_previous copia lo aún imputable); PATCH reemplaza
    # entries (solo abierta o devuelta; status no se acepta). submit compara con asistencia (comparison) y exige justification si la diferencia
    # supera hojas_tiempo.tolerancia_minutos (422 timesheet_difference_unjustified); approve y reject (devolver, con reason) los decide el jefe,
    # RRHH o el responsable de un proyecto de la hoja, nunca el titular; con flujo «timesheet» publicado, el centro de aprobaciones (409 managed_by_flow).
    ("TSH", 2, "time.timesheets", "/timesheets", "Timesheet", "employment_id:id person_name?:s period_start:d period_end:d status:e(open|submitted|approved|rejected|locked) total_hours:s justification?:s submitted_at?:dt approved_at?:dt decided_by_user_id?:id decision_reason?:s locked_at?:dt editable:b entries:ao comparison?:j requires_justification?:b approval_request_id?:id approval?:j allowed_actions:a", "LCRU", "submit approve reject"),
    # TSH-4 · Costeo del tiempo aprobado (from, to, group_by project|client|cost_center|person, project_id): horas y total por grupo; por persona,
    # su costo y su costo por hora (sensibles: time.timesheets.cost.view; la lectura queda en data_access_logs). Lo ven el jefe de su alcance y el
    # responsable de su proyecto. Se costea al aprobar: tarifa del miembro o sueldo vigente / hojas_tiempo.horas_mes_costeo.
    ("TSH", 2, "time.timesheets", "/project-costs", "ProjectCost", "group_by:e(project|client|cost_center|person) group_key:s group_name:s hours:s uncosted_lines:i total_cost?:m project_id?:id client_name?:s billable?:b budget_hours?:s employment_id?:id person_name?:s person_cost!:m hourly_cost!:m", "L", ""),
    # ---------- Fase 3 ----------
    # CPT-1 · CPT-2 · CPT-3 · Conceptos con versiones y vigencia: los cambios van al borrador (draft) y entran al cálculo al publicar (RN-CPT-01);
    # afectaciones por base; retirar no borra (RN-CPT-02). Los del paquete de país (is_system) no cambian su afectación legal (RN-CPT-03).
    ("CPT", 3, "payroll.concepts", "/payroll-concepts", "PayrollConcept", "code:s name:s kind:e(earning|deduction|employee_contribution|employer_contribution|tax|benefit|provision|informative) category?:s is_system?:b is_remunerative?:b calculation_method?:e(fixed|formula|input|percentage|table) print_on_payslip?:b sort_order?:i statutory_code?:s statutory_code_verified?:b pack_version?:s status?:e(draft|active|inactive) formula?:s condition?:s rounding?:e(none|half_up|down|up) applies_to_regimes?:a applies_to_period_kinds?:a affectations?:ao depends_on?:a version_id?:id valid_from?:d valid_to?:d has_draft?:b draft?:j versions?:ao accounting?:ao statutory_mappings?:ao template?:j notes?:s archived_at?:dt archive_reason?:s allowed_actions?:a version?:i", "LCRU", "publish retire"),
    # CPT-4 · Plan de cuentas de la planilla (ADR 0020: formato contable genérico); se consulta con payroll.concepts.view y se edita con payroll.accounting_accounts.update.
    ("NOM", 3, "payroll.regimes", "/payroll-regimes", "PayrollRegime", "code:s country:s name:s kind?:s supported?:b rules:j status:e(active|retired)", "LR", ""),
    ("NOM", 3, "payroll.entity_annual_figures", "/legal-entity-annual-figures", "LegalEntityAnnualFigure", "legal_entity_id:id fiscal_year:i net_sales:m uit_value:m sales_in_uit:n average_headcount?:n source_document_id?:id", "LCRU", ""),
    ("NOM", 3, "payroll.construction_works", "/construction-works", "ConstructionWork", "legal_entity_id:id site_id?:id code:s name:s budget?:m budget_in_uit?:n special_regime_applies?:b regime_applied?:e(pe_construccion|pe_general) assigned_workers?:i starts_on:d ends_on?:d status:e(planned|in_progress|suspended|finished)", "LCRU", "finish"),
    ("NOM", 3, "payroll.construction_assignments", "/construction-assignments", "ConstructionAssignment", "employment_id:id construction_work_id:id construction_work_code?:s construction_work_name?:s category:e(operario|oficial|peon) specialty_code?:s valid_from:d valid_to?:d", "LCR", "cancel"),
    ("NOM", 3, "payroll.agrarian_benefit_options", "/agrarian-benefit-options", "AgrarianBenefitOption", "employment_id:id benefit_payment:e(prorated_daily|semiannual) document_id?:id reason?:s valid_from:d valid_to?:d", "LCR", ""),
    ("NOM", 3, "payroll.agrarian_season_calls", "/agrarian-season-calls", "AgrarianSeasonCall", "legal_entity_id:id season_name:s season_starts_on:d call_deadline?:d status:e(draft|sent|closed) sent_at?:dt invitees?:ao", "LCR", "send close"),
    # PER-1 · Grupos de planilla (lectura con payroll.periods.view; configurar por EXTRA con payroll.payroll_groups.update).
    ("PER", 3, "payroll.periods", "/payroll-groups", "PayrollGroup", "code:s name:s legal_entity_id:id legal_entity_name?:s pay_frequency:e(monthly|biweekly|weekly) labor_regime_code?:s currency:s payment_day?:i cutoff_day?:i status:e(active|inactive) members_count?:i", "LR", ""),
    # PER-1 · Periodo de planilla (ME-19); calcular y simular son de PER-4/PER-7 y registrar el pago de PER-10.
    ("PER", 3, "payroll.periods", "/payroll-periods", "PayrollPeriod", "payroll_group_id:id payroll_group_name?:s legal_entity_id?:id kind:e(regular|gratification|cts|profit_sharing|settlement|special) period_year:i period_number:i starts_on:d ends_on:d payment_date?:d attendance_from?:d attendance_to?:d statutory_period_code?:s status:e(open|incidents_closed|calculated|in_review|approved|closed|paid|accounted) submitted_at?:dt approved_at?:dt closed_at?:dt time_consumed_at?:dt return_reason?:s reopen_reason?:s counts?:j last_run?:j complements_period_id?:id paid_at?:dt payment_method?:s approval?:j simulation_run_id?:id allowed_actions:a totals!?:j", "LCR", "calculate simulate submit approve reject close reopen mark-paid"),
    # PER-2 · Incidencias del periodo: la única vía de los valores variables al cálculo; aprobar y rechazar van por EXTRA.
    ("PER", 3, "payroll.incidents", "/payroll-incidents", "PayrollIncident", "payroll_period_id:id employment_id:id person_name?:s employee_code?:s payroll_concept_id?:id concept_code?:s concept_name?:s quantity?:s rate?:s amount?:m source:e(manual|import|attendance|absence|overtime|loan|advance|expense|retroactive|benefit|union|system) source_type?:s source_id?:id retro_period_id?:id notes?:s status:e(pending|approved|applied|rejected) created_by_name?:s decided_at?:dt decision_reason?:s editable?:b allowed_actions:a", "LCRUD", ""),
    ("PER", 3, "payroll.results", "/payroll-results", "PayrollResult", "period_id:id employment_id:id earnings!:m deductions!:m employer_contributions!:m net!:m lines!:j trace!:j", "LR", ""),
    ("BOL", 3, "payroll.payslips", "/payslips", "Payslip", "payroll_period_id:id employment_id:id legal_entity_id:id number:s kind:e(regular|gratification|cts|profit_sharing|settlement|rectification) version:i status:e(generated|published|viewed|acknowledged|voided) employee_name?:s employee_code?:s period_label?:s gross?:m deductions?:m net?:m employer_contributions?:m lines?:ao requires_acknowledgement?:b is_imported?:b rectifies_payslip_id?:id document_id?:id generated_at?:dt published_at?:dt first_viewed_at?:dt acknowledged_at?:dt voided_at?:dt void_reason?:s retention_until?:d deliveries?:ao allowed_actions?:a", "LR", "publish void"),
    ("BSO", 3, "payroll.benefit_runs", "/benefit-runs", "BenefitRun", "legal_entity_id:id kind:e(cts|gratification|profit_sharing) period:s status:e(open|calculated|approved|closed) totals!?:j", "LCR", "calculate approve close"),
    # PRE-1 · ME-21 · Préstamo con cronograma (cuotas con fecha, periodo de descuento y saldo); refinanciar y pago anticipado son EXTRA.
    ("PRE", 3, "payroll.loans", "/loans", "Loan", "employment_id:id number:s employee_name?:s principal!:m interest_rate?:s installments:i first_due_on?:d purpose?:s schedule!?:ao balance!:m status:e(requested|approved|rejected|disbursed|active|paid|refinanced|cancelled|settled_on_termination) refinanced_from_loan_id?:id disbursed_on?:d closed_on?:d closed_reason?:s allowed_actions:a", "LCRU", "approve reject disburse cancel"),
    # PRE-2 · ME-22 · Adelanto con el periodo en que se descuenta (RN-PRE-07: si está en aprobación o cerrado, el siguiente).
    ("PRE", 3, "payroll.salary_advances", "/salary-advances", "SalaryAdvance", "employment_id:id kind:e(scheduled_advance|earned_wage) amount!:m accrued_basis!?:m channel:e(bank|wallet) period_code:s payroll_period_id?:id status:e(requested|approved|rejected|paid|deducted|cancelled) decision_reason?:s payment_reference?:s paid_at?:dt moved_to_next_period?:b approved_by_policy?:b payout?:j allowed_actions:a", "LCR", "approve reject pay cancel"),
    ("DEC", 3, "payroll.declaration_files", "/declaration-files", "DeclarationFile", "legal_entity_id:id kind:e(plame|t_registro|afpnet) period_code:s payroll_period_id?:id is_rectification:b rectifies_filing_id?:id status:e(draft|generated|validated|with_errors|submitted|accepted|observed|rejected|rectified) validation_report?:j draft_only:b due_on?:d overdue:b external_reference?:s submitted_at?:dt accepted_at?:dt observation?:s rectification_reason?:s submission_document_id?:id responsible_user_id?:id paid_at?:dt payment_reference?:s payment_document_id?:id files:ao", "LCR", "validate mark-submitted rectify"),
    ("DEC", 3, "payroll.registry_profiles", "/employments/{employment_id}/registry-profiles", "RegistryProfile", "worker_type_code:s labor_regime_code:s occupational_category_code?:s occupation_code:s education_status_code:s contract_type_code:s has_disability!:b is_unionized!:b alternative_working_regime:b subject_to_max_working_time:b subject_to_night_shift:b special_situation_code:s payment_type_code:s pay_periodicity_code:s initial_basic_remuneration!:m worker_situation_code:s fifth_category_exempt:b tax_treaty_code:s is_tax_resident:b sctr_health:e(none|essalud|eps) sctr_pension:e(none|onp|insurer) eps_code?:s essalud_vida?:b agrarian_benefit_payment?:e(prorated_daily|semiannual) completeness:e(draft|ready|blocked) missing_fields:a valid_from:d valid_to?:d validation?:j", "LCR", "validate"),
    ("DEC", 3, "payroll.external_income_declarations", "/external-income-declarations", "ExternalIncomeDeclaration", "employment_id:id fiscal_year:i kind:e(previous_employer|concurrent_employer) employer_tax_id?:s employer_name?:s period_from?:d period_to?:d gross_income!:m exempt_income!?:m tax_withheld!:m monthly_detail!?:j this_employer_withholds?:b document_id?:id received_on?:d validated_on?:d applies_from_month?:i rejection_reason?:s superseded_by_id?:id status:e(received|validated|superseded|rejected) allowed_actions?:a", "LCR", "validate reject supersede"),
    ("DEC", 3, "payroll.fifth_category_ledger", "/fifth-category-ledger", "FifthCategoryLedgerEntry", "employment_id:id employee_code?:s person_name?:s legal_entity_name?:s payroll_run_id?:id run_status?:s fiscal_year:i period_month:i sequence:i entry_kind:e(monthly|final_adjustment|refund|prior_employer|correction) gross_annual_income!:m deduction_amount:m net_annual_income!:m annual_tax!:m prior_withholdings_deducted:m divisor?:i ordinary_withholding!:m additional_withholding!:m withholding_amount!:m uit_value:m parameters:j trace:j engine_version:s", "LR", ""),
    ("DEC", 3, "payroll.fifth_category_refunds", "/fifth-category-refunds", "FifthCategoryRefund", "employment_id:id fiscal_year:i origin:e(termination|december_adjustment|worker_declaration) amount!:m refunded_on?:d compensated_amount!:m balance!?:m compensations!?:ao compensation_period?:s authority_refund_reference?:s calculated_by_user_id?:id refunded_by_user_id?:id status:e(pending|refunded|compensated|authority_requested|closed) allowed_actions?:a", "LCR", "refund compensate request-authority-refund close"),
    ("DEC", 3, "payroll.file_layouts", "/statutory-file-layouts", "StatutoryFileLayout", "country:s filing_kind:s structure_code:s name:s file_name_pattern:s file_extension?:s layout_version:s field_separator?:s encoding:s line_ending:e(CRLF|LF) fields:j verified:b valid_from:d valid_to?:d", "LR", ""),
    ("DEC", 3, "payroll.parametric_tables", "/parametric-tables", "ParametricTable", "table_number:i name:s source_annex?:s items:j", "LR", ""),
    # PRV-1 · Provisión mensual por empresa (totales por tipo) y línea por relación y tipo (montos con permiso de sueldos).
    ("PRV", 3, "payroll.provisions", "/provision-runs", "ProvisionRun", "legal_entity_id:id period_code:s payroll_period_id?:id status:e(draft|calculated|approved|posted) currency?:s totals:j employments:i warnings:ao calculated_at?:dt journal_entry_id?:id", "LR", ""),
    ("PRV", 3, "payroll.provisions", "/provisions", "Provision", "provision_run_id:id legal_entity_id:id period:s kind:e(cts|gratification|vacation|extraordinary_bonus|other) employment_id:id employee_name?:s employee_code?:s cost_center_id?:id amount!?:m accumulated_amount!?:m previous_accumulated!?:m paid_amount!?:m adjustment_amount!?:m", "L", ""),
    # PRV-2 · PRV-3 · Asiento con cuadre y reglas faltantes (RN-PRV-01, RN-PRV-02); exportar exige que cuadre; reversa es EXTRA.
    ("PRV", 3, "payroll.accounting_entries", "/accounting-entries", "AccountingEntry", "legal_entity_id:id source:e(payroll|provision|settlement|contractor|expense|manual) period:s entry_date:d description?:s payroll_period_id?:id provision_run_id?:id status:e(draft|approved|exported|posted|voided) balanced:b complete:b missing_rules:ao total_debit:m total_credit:m currency:s external_reference?:s resend_required:b exported_at?:dt posted_at?:dt reverses_entry_id?:id void_reason?:s lines:ao export?:j allowed_actions:a", "LCR", "post export"),
    ("LIQ", 3, "payroll.settlements", "/settlements", "Settlement", "employment_id:id employee_name?:s employee_code?:s legal_entity_id?:id termination_id?:id termination_date:d reason_code?:s reason_name?:s status:e(draft|calculated|pending_approval|approved|paid|documents_delivered|voided) severance_applies:b include_pending_salary:b deductions?:ao lines!?:ao totals!?:j total!?:m periods?:j errors?:ao warnings?:ao due_on?:d due_at?:dt due_status?:e(no_deadline|on_time|due_soon|overdue|paid_on_time|paid_late) paid_on?:d payment_reference?:s calculated_at?:dt calculated_by_user_id?:id submitted_at?:dt approved_at?:dt approved_by_user_id?:id return_reason?:s void_reason?:s documents?:ao approval?:j allowed_actions:a version?:i", "LCRU", "calculate approve mark-paid void"),
    ("LOC", 3, "payroll.contractors", "/contractors", "Contractor", "person_id?:id person_name?:s legal_entity_id:id legal_entity_name?:s business_name?:s tax_id?:s tax_id_masked?:s service_description?:s is_tax_resident:b bank_code?:s bank_account_type?:s bank_account_number?:s bank_interbank_code?:s bank_account_masked?:s bank_currency?:s status:e(active|inactive) ended_on?:d end_reason?:s fee!:m active_engagement?:j has_active_suspension:b engagements?:ao suspensions?:ao employment_ids?:a allowed_actions:a", "LCRU", "end"),
    ("LOC", 3, "payroll.contractor_invoices", "/contractor-invoices", "ContractorInvoice", "contractor_id:id contractor_engagement_id:id contractor_name?:s engagement_title?:s legal_entity_id?:id responsible_user_id?:id invoice_series?:s invoice_number:s number:s issued_on:d period_code?:s service_from?:d service_to?:d description?:s gross!:m withholding!:m net!:m withholding_rate?:s withholding_applies:b withholding_reason?:s pending_validation:b withholding_detail?:j has_file:b status:e(received|approved|rejected|paid|voided) approved_by_user_id?:id approved_at?:dt rejection_reason?:s void_reason?:s paid_on?:d payment_reference?:s payment_batch_id?:id managed_by_flow:b approval?:j allowed_actions:a", "LCRU", "approve reject mark-paid"),
    # ---------- Fase 4 ----------
    ("ATS", 4, "recruiting.requisitions", "/job-requisitions", "JobRequisition", "code:s title:s position_id?:id job_profile_id?:id org_unit_id?:id site_id?:id legal_entity_id?:id openings:i work_modality?:e(onsite|remote|hybrid) employment_kind?:s description?:s requirements?:s benefits_text?:s salary_range!?:j recruiter_user_id?:id hiring_manager_user_id?:id selection_team:a internal:b status:e(draft|pending_approval|approved|open|on_hold|filled|cancelled) submitted_at?:dt approved_at?:dt opened_at?:dt closed_at?:dt return_reason?:s cancellation_reason?:s managed_by_flow:b approval?:j postings:ao recruitment_pipeline_id?:id application_form?:j applications_count?:i allowed_actions:a", "LCRU", "submit approve publish hold close"),
    # ATS-6 · ATS-7 · Ficha única del candidato (RN-ATS-05): datos, CV, experiencia, educación, pretensión (sensible), fuente, etiquetas, base de talento, postulaciones, notas internas, documentos, entrevistas, evaluaciones y actividad.
    ("ATS", 4, "recruiting.candidates", "/candidates", "Candidate", "first_name:s last_name:s full_name?:s email?:s phone?:s location?:s source:e(career_site|referral|job_board|social_network|agency|internal|import|manual) source_detail?:s summary?:s skills:a years_experience?:i tags:a talent_pool_opt_in:b retention_until?:d anonymized:b is_internal:b person_id?:id employment_id?:id resume_file_id?:id has_document?:b has_accommodation_request?:b consent_at?:dt salary_expectation!?:m accommodation_needs!?:s experiences?:ao education?:ao applications?:ao notes?:ao documents?:ao interviews?:ao evaluations?:ao activity?:ao", "LCRU", "anonymize"),
    # ATS-4 · ATS-5 · ME-06 · Postulación con su etapa del tablero, fuente, respuestas y marcas para revisión (nunca descarta sola).
    ("ATS", 4, "recruiting.applications", "/applications", "Application", "candidate_id:id candidate_name?:s requisition_id:id requisition_code?:s requisition_title?:s stage?:j status:e(new|active|offer|hired|rejected|withdrawn) source?:s is_internal:b flagged_for_review:b review_flags:ao answers:j expected_salary!?:m referred_by_employment_id?:id rejection_reason_code?:s rejection_message?:s applied_at?:dt stage_entered_at?:dt allowed_actions:a", "LCR", "move-stage reject withdraw"),
    # ATS-7 · Grupos de la base de talento.
    ("ATS", 4, "recruiting.talent_pools", "/talent-pools", "TalentPool", "name:s description?:s members:i candidate_ids:a", "LCRUD", ""),
    # ATS-5 · Plantillas de proceso de selección con sus etapas (y acciones automáticas por etapa).
    ("ATS", 4, "recruiting.requisitions", "/recruitment-pipelines", "RecruitmentPipeline", "name:s is_default:b stages:ao requisitions?:i", "LCRU", ""),
    ("ENT", 4, "recruiting.interviews", "/interviews", "Interview", "application_id:id candidate_id?:id candidate_name?:s requisition_id?:id requisition_title?:s legal_entity_id?:id kind:e(hr|technical|panel|cultural|final|other) mode:e(onsite|video|phone) starts_at:dt ends_at:dt location?:s meeting_url?:s scorecard_template_id?:id interviewer_ids:a interviewers:ao scorecards_submitted:i status:e(scheduled|completed|cancelled|no_show) candidate_response:e(pending|confirmed|reschedule_requested) candidate_response_note?:s reschedule_count:i cancel_reason?:s completed_at?:dt allowed_actions:a", "LCRU", "complete cancel"),
    ("ENT", 4, "recruiting.scorecards", "/scorecards", "Scorecard", "interview_id:id interviewer_id:id interviewer_name?:s recommendation:e(strong_no|no|neutral|yes|strong_yes) overall_score?:s notes?:s submitted_at:dt ratings:ao", "LCR", ""),
    ("ENT", 4, "recruiting.scorecard_templates", "/scorecard-templates", "ScorecardTemplate", "name:s guide?:s job_profile_id?:id scale_min:i scale_max:i version:i replaces_template_id?:id status:e(draft|active|retired) published_at?:dt criteria:ao allowed_actions:a", "LCRU", ""),
    ("ENT", 4, "recruiting.offers", "/offers", "Offer", "application_id:id candidate_id?:id candidate_name?:s requisition_id?:id requisition_title?:s legal_entity_id?:id position_id?:id job_profile_id?:id version:i replaces_offer_id?:id template_id?:id salary!?:m salary_band!?:j over_band:b salary_justification?:s start_date:d contract_type_id?:id benefits_text?:s document_body!?:s status:e(draft|in_review|pending_approval|approved|sent|accepted|declined|expired|withdrawn) managed_by_flow:b approval?:j return_reason?:s withdraw_reason?:s decline_reason?:s sent_at?:dt expires_at?:dt responded_at?:dt acceptance?:j hired_at?:dt onboarding_process_id?:id allowed_actions:a", "LCRU", "submit approve send withdraw"),
    # ONB-3 · Plantillas de onboarding versionadas (criterios por empresa, sede, unidad y puesto; tareas por hito relativo al ingreso). Solo un borrador se edita (PATCH con tasks); publicar, retirar y versión nueva son acciones.
    ("ONB", 4, "onboarding.templates", "/onboarding-templates", "OnboardingTemplate", "name:s kind:e(onboarding|offboarding) description?:s legal_entity_id?:id site_id?:id org_unit_id?:id job_profile_id?:id is_default:b version:i replaces_template_id?:id probation_review_template_id?:id probation_review_template_name?:s status:e(draft|active|inactive) published_at?:dt tasks_count:i tasks?:ao allowed_actions:a", "LCRU", "publish retire"),
    # ONB-1 · ONB-2 · ONB-4 · Proceso de pre-ingreso y onboarding (ME-08). Crear es registrar el pre-ingreso (person, hire, documents) y enviar el enlace personal; el alta directa crea su proceso sola (employee.hired). preboarding resume el avance de lo solicitado sin datos sensibles.
    ("ONB", 4, "onboarding.processes", "/onboarding-processes", "OnboardingProcess", "kind:e(onboarding|offboarding) status:e(preboarding|in_progress|paused|completed|cancelled) status_reason?:s reference_date:d person_id?:id person_name?:s employment_id?:id legal_entity_id?:id legal_entity_name?:s template_id?:id template_name?:s progress:i tasks_total:i tasks_done:i overdue_tasks:i required_total:i required_done:i delayed:b delay_causes:ao preboarding?:j started_at?:dt completed_at?:dt checkpoints?:ao tasks?:ao allowed_actions:a", "LCR", "complete cancel"),
    # OFF-1 a OFF-5 · Proceso de salida (ME-09) que nace del cese (COL-11, RN-OFF-01): plantilla por motivo y puesto, tareas con responsable,
    # sucesor (RN-OFF-03), documentos del despido (RN-OFF-07), liquidación y documentos de cese de solo lectura (OFF-5); el motivo detallado,
    # la marca de recontratable y la justificación del despido exigen onboarding.offboardings.exit_reason.view (RN-OFF-05).
    ("OFF", 4, "onboarding.offboardings", "/offboarding-processes", "OffboardingProcess", "employment_id:id employee_name?:s employee_code?:s legal_entity_id?:id termination_id:id termination_category:e(resignation|dismissal|contract_end|mutual_agreement|retirement|death|probation_failure|other) reason_code!?:s reason_name!?:s reason_detail!?:s is_rehire_eligible!?:b notice_date?:d last_working_day:d termination_date:d template_id?:id template_name?:s successor_employment_id?:id successor_name?:s letter_document_id?:id charge_letter_document_id?:id disciplinary_case_id?:id dismissal_justification!?:s progress:i tasks?:ao settlement?:j termination_documents?:ao pending_assets?:i assets_to_return?:ao direct_reports?:i pending_approvals?:i requirements?:ao exit_interview_recorded?:b exit_survey_sent_at?:dt access_revoked_at?:dt status:e(not_started|in_progress|pending_settlement|completed|cancelled) allowed_actions?:a completed_at?:dt", "LRU", "start complete cancel"),
    # OFF-2 · Plantillas de salida por motivo, empresa, sede, unidad y puesto; publicar y retirar son acciones.
    ("OFF", 4, "onboarding.templates", "/offboarding-templates", "OffboardingTemplate", "name:s termination_category?:e(resignation|dismissal|contract_end|mutual_agreement|retirement|death|probation_failure|other) legal_entity_id?:id site_id?:id org_unit_id?:id job_profile_id?:id is_default:b tasks:ao status:e(draft|active|inactive) allowed_actions?:a", "LCRU", "publish retire"),
    # OKR-1 · OKR-2 · OKR-3 · Objetivos (ME-27) con resultados clave; el avance lo calcula el servidor (RN-OKR-01, RN-OKR-02).
    # Enviar, aprobar, devolver, marcar en riesgo, modificar meta, cancelar y registrar avance son acciones (EXTRA).
    ("OKR", 4, "performance.objectives", "/objectives", "Objective", "goal_cycle_id?:id cycle_name?:s level:e(company|org_unit|individual) owner_employment_id?:id owner_name?:s org_unit_id?:id org_unit_name?:s parent_goal_id?:id parent_title?:s title:s description?:s weight?:s progress_pct:s status:e(draft|pending_approval|active|at_risk|closed|cancelled) visibility:e(public|team|private) starts_on?:d due_on?:d confidence?:e(low|medium|high) last_checkin_on?:d stale:b approved_at?:dt return_reason?:s final_score?:s closing_comment?:s closed_at?:dt cancel_reason?:s revision:i key_results:ao revisions?:ao allowed_actions:a", "LCRU", "close"),
    # CMP-1 · Catálogo de competencias por familia, transversales o específicas, con niveles y conductas (levels); archivar en lugar de borrar (RN-CMP-01).
    ("CMP", 4, "performance.competencies", "/competencies", "Competency", "code:s name:s description?:s kind:e(core|leadership|functional|technical) family?:s scope:e(transversal|specific) active_from?:d active_until?:d status:e(active|archived) scale_version:i levels:ao in_use:b archived_at?:dt", "LCRU", "archive"),
    # CMP-3 · Catálogo de habilidades técnicas y certificaciones, separado del de competencias; validity_months: vigencia de una validación (RN-CMP-06).
    ("CMP", 4, "performance.skills", "/skills", "Skill", "code:s name:s category?:s description?:s kind:e(skill|certification) max_level:i validity_months?:i status:e(active|archived) holders?:i archived_at?:dt", "LCRU", "archive"),
    ("DES", 4, "performance.cycles", "/review-cycles", "ReviewCycle", "name:s description?:s kind:e(d90|d180|d270|d360) period_start:d period_end:d cutoff_date?:d evaluation_due_on?:d feedback_due_on?:d legal_entity_id?:id legal_entity_name?:s review_template_id:id review_template_name?:s goal_cycle_id?:id goal_cycle_name?:s level_templates?:ao self_weight?:s manager_weight?:s peer_weight?:s report_weight?:s other_weight?:s goals_weight?:s anonymous_peers:b min_anonymous_responses:i min_tenure_days?:i population_filters?:j status:e(draft|nomination|in_progress|calibration|results_published|closed|cancelled) cloned_from_cycle_id?:id launched_at?:dt evaluation_closed_at?:dt results_published_at?:dt closed_at?:dt cancelled_at?:dt cancellation_reason?:s counts:j allowed_actions:a", "LCRU", "launch start-calibration close"),
    ("DES", 4, "performance.reviews", "/review-cycle-participants", "ReviewCycleParticipant", "performance_cycle_id:id cycle_name?:s employment_id:id employee_code?:s person_name?:s org_unit_id?:id org_unit_name?:s job_profile_id?:id job_profile_name?:s manager_employment_id?:id manager_name?:s review_template_id?:id status:e(pending|in_progress|completed|excluded) is_manual:b exclusion_reason?:s progress:j final_score!?:s final_rating_label!?:s calibrated_score!?:s calibrated_rating_label!?:s results_published_at?:dt feedback_held_at?:dt acknowledged_at?:dt acknowledgement_comment?:s report_document_id?:id allowed_actions:a", "R", ""),
    ("DES", 4, "performance.reviews", "/reviews", "Review", "performance_cycle_id:id cycle_name:s cycle_status:s participant_id:id employment_id:id person_name?:s reviewer_employment_id?:id reviewer_name?:s relationship:e(self|manager|peer|direct_report|other) status:e(pending|in_progress|submitted|declined|calibrated|published|acknowledged|cancelled) nomination_status:e(approved|proposed|rejected) due_on?:d overdue:b overall_score?:s overall_comment?:s form?:j answers?:ao started_at?:dt submitted_at?:dt reopen_reason?:s cancellation_reason?:s period_feedback?:j allowed_actions:a", "LRU", ""),
    ("DES", 4, "performance.cycles", "/review-templates", "ReviewTemplate", "name:s description?:s rating_scale_id?:id rating_scale?:j status:e(draft|published|archived) version:i previous_version_id?:id published_at?:dt sections:ao in_use:b allowed_actions:a", "LR", ""),
    ("DES", 4, "performance.cycles", "/rating-scales", "RatingScale", "name:s description?:s min_value:s max_value:s levels:ao status:e(active|archived) in_use:b", "LR", ""),
    ("FBK", 4, "performance.one_on_ones", "/one-on-one-series", "OneOnOneSeries", "manager_employment_id:id manager_name:s report_employment_id:id report_name:s my_role:e(manager|report) cadence:e(weekly|biweekly|monthly|custom) cadence_days?:i is_active:b closed_at?:dt closed_reason?:s next_meeting_id?:id next_meeting_at?:dt last_held_at?:dt open_commitments:i meetings?:ao allowed_actions:a", "LCR", ""),
    ("FBK", 4, "performance.one_on_ones", "/one-on-ones", "OneOnOne", "series_id:id scheduled_at:dt status:e(scheduled|held|cancelled) held_at?:dt held_by_name?:s shared_notes?:s cancellation_reason?:s manager_employment_id:id manager_name:s report_employment_id:id report_name:s items:ao carried_commitments:ao allowed_actions:a", "R", "complete cancel"),
    ("FBK", 4, "performance.feedback", "/feedback", "Feedback", "about_employment_id:id about_name:s author_name?:s is_mine:b kind:e(praise|constructive|note) content:s visibility:e(recipient|recipient_and_manager|manager_only|private) is_anonymous:b competency_id?:id competency_name?:s goal_id?:id goal_title?:s feedback_request_id?:id", "LCR", ""),
    ("FBK", 4, "performance.feedback", "/feedback-requests", "FeedbackRequest", "requester_name:s asked_user_id:id asked_name:s about_employment_id:id about_name:s question:s due_on?:d status:e(pending|answered|declined|expired) competency_id?:id goal_id?:id decline_reason?:s answered_at?:dt is_for_me:b allowed_actions:a", "LC", ""),
    # ---------- Fase 5 ----------
    # LMS-1 · Catálogo de cursos: categorías, proveedores y cursos (internos o externos) con lecciones y evaluación.
    ("LMS", 5, "learning.courses", "/course-categories", "CourseCategory", "code:s name:s parent_id?:id courses_count?:i", "LC", ""),
    ("LMS", 5, "learning.courses", "/training-providers", "TrainingProvider", "name:s tax_id?:s contact?:s", "LC", ""),
    ("LMS", 5, "learning.courses", "/courses", "Course", "code:s title:s course_category_id?:id category_name?:s description?:s modality:e(self_paced|live_online|onsite|blended|external) duration_minutes?:i is_mandatory:b validity_months?:i training_provider_id?:id provider_name?:s passing_score?:s certificate_template_id?:id compliance_tag:e(none|safety|harassment|privacy|induction|other) competency_id?:id competency_level?:i content_version:i status:e(draft|published|archived) published_at?:dt lessons?:ao assessment?:j enrolled_count?:i allowed_actions:a", "LCRU", "publish archive"),
    # LMS-5 · LMS-6 · Inscripciones (ME-28): se crean al asignar un curso o por regla; vencer y completar los hace el sistema.
    ("LMS", 5, "learning.enrollments", "/enrollments", "Enrollment", "course_id:id course_title?:s course_code?:s employment_id:id person_name?:s employee_code?:s org_unit_id?:id org_unit_name?:s source:e(assigned|self_enrolled|onboarding|development_plan|compliance) is_mandatory:b status:e(not_started|in_progress|completed|overdue|failed|cancelled) progress_pct:i due_on?:d started_at?:dt completed_at?:dt completed_late:b score?:s expires_on?:d course_version?:i cancelled_reason?:s certificate_id?:id allowed_actions:a", "LR", "reset"),
    ("LMS", 5, "learning.enrollments", "/course-assignment-rules", "CourseAssignmentRule", "course_id:id course_title?:s target_kind:e(individual|team|org_unit|job_profile|site|legal_entity|all|new_hires) employment_id?:id org_unit_id?:id job_profile_id?:id site_id?:id legal_entity_id?:id target_name?:s due_days?:i recurrence_months?:i is_mandatory:b is_active:b", "LCR", ""),
    # LMS-7 · LMS-8 · Plan anual de capacitación y capacitaciones presenciales o externas con asistencia.
    ("LMS", 5, "learning.training_plans", "/training-plans", "TrainingPlan", "name:s fiscal_year:i legal_entity_id?:id legal_entity_name?:s budget_amount?:m notes?:s status:e(draft|approved|in_progress|closed) approved_at?:dt closed_at?:dt items?:ao totals?:j allowed_actions:a", "LCRU", "approve close"),
    ("LMS", 5, "learning.enrollments", "/training-sessions", "TrainingSession", "course_id:id course_title?:s training_plan_item_id?:id title?:s starts_at:dt ends_at:dt site_id?:id org_unit_id?:id location_text?:s meeting_url?:s instructor_name?:s training_provider_id?:id capacity?:i cost?:m evidence_file_id?:id status:e(scheduled|held|cancelled) attendees?:ao attended_count?:i allowed_actions:a", "LCR", ""),
# CAR-1 · Plan de desarrollo individual: parte de las brechas (gap_competency_ids) y admite acciones propias; el colaborador da su conformidad (/me) y el jefe lo activa.
    ("CAR", 5, "careers.development_plans", "/development-plans", "DevelopmentPlan", "employment_id:id employee_name?:s org_unit_name?:s title:s origin:e(review|succession|career|self|manager) performance_cycle_id?:id target_job_profile_id?:id target_job_profile_name?:s starts_on?:d due_on?:d status:e(draft|active|completed|cancelled) progress_pct:i employee_agreed_at?:dt employee_agreement_comment?:s activated_at?:dt completed_at?:dt closing_notes?:s cancelled_at?:dt cancel_reason?:s actions:ao allowed_actions:a", "LCRU", "activate complete"),
    # CAR-2 · Ruta de carrera entre puestos de catálogo: cada paso va de un puesto origen (vacío = entrada) a un destino; varios pasos desde un mismo origen son una bifurcación.
    ("CAR", 5, "careers.paths", "/career-paths", "CareerPath", "name:s description?:s job_family_id?:id status:e(active|archived) archived_at?:dt steps:ao allowed_actions:a", "LCRU", "archive"),
    # CAR-4 · Sucesión de una posición crítica (no de un puesto de catálogo); los sucesores son confidenciales (permiso propio) y cada uno lleva preparación y comentario.
    ("CAR", 5, "careers.succession_plans", "/succession-plans", "SuccessionPlan", "position_id:id position_code?:s position_title?:s org_unit_id?:id org_unit_name?:s incumbent_employment_id?:id incumbent_name?:s criticality:e(low|medium|high) vacancy_risk?:e(low|medium|high) notes?:s status:e(active|under_review|archived) review_reason?:s review_flagged_at?:dt ready_now_count:i at_risk:b successors!:ao archived_at?:dt allowed_actions:a", "LCRU", "archive"),
    # CAR-6 · CAR-7 · Sesión de revisión de talento por unidad: participantes autorizados, 9-box, sucesión, planes y acuerdos; al cerrarse guarda una foto.
    ("CAR", 5, "careers.talent_reviews", "/talent-reviews", "TalentReview", "name:s org_unit_id?:id org_unit_name?:s performance_cycle_id?:id potential_questionnaire_id?:id scheduled_on?:d status:e(draft|in_session|closed) started_at?:dt closed_at?:dt summary?:s participants:ao agreements:ao snapshot!?:j allowed_actions:a", "LCRU", "close"),
    ("COM", 5, "compensation.bands", "/salary-bands", "SalaryBand", "name:s band_key?:id job_level_id?:id job_family_id?:id job_category_id?:id job_profile_id?:id legal_entity_id?:id site_id?:id country_code?:s min!:m mid!?:m max!:m valid_from:d valid_to?:d change_reason?:s", "LCRU", ""),
    ("COM", 5, "compensation.cycles", "/compensation-cycles", "CompensationCycle", "name:s fiscal_year:i legal_entity_id?:id effective_on:d proposals_due_on?:d budget!?:m budget_pct?:s guidelines?:j population_filters?:j status:e(draft|open|hr_review|finance_review|executive_review|approved|applied|cancelled)", "LCRU", ""),
    ("COM", 5, "compensation.proposals", "/compensation-proposals", "CompensationProposal", "cycle_id:id employment_id:id current!:m proposed!:m increase_pct?:s reason:e(merit|promotion|market|equity|other) justification?:s status:e(draft|submitted|hr_approved|finance_approved|approved|rejected|applied) band_position?:s compa_ratio!?:s performance_score!?:s guideline_pct?:s exceeds_budget:b out_of_band:b", "LRU", "submit approve reject"),
    ("COM", 5, "compensation.pay_equity", "/pay-equity-categories", "PayEquityCategory", "name:s job_profile_ids:a functions:s responsibility:s requirements:s valid_from:d", "LCRU", ""),
    # BNF-1 · BNF-2 · Catálogo de beneficios con planes, costos (el de la empresa es sensible), concepto de planilla y reglas de elegibilidad; archivar es una acción.
    ("BNF", 5, "benefits.benefits", "/benefits", "Benefit", "code:s name:s category:e(insurance|health_plan|food|transport|education|discount|wellness|other) description?:s provider_name?:s legal_entity_id?:id legal_entity_name?:s is_legal:b is_remunerative:b cost_employer!?:m cost_employee?:m payroll_concept_id?:id payroll_concept_code?:s employer_payroll_concept_id?:id employer_payroll_concept_code?:s requires_enrollment:b requires_approval:b allows_dependents:b max_dependents?:i capacity?:i show_value:b usage_instructions?:s starts_on?:d ends_on?:d status:e(active|archived) archived_at?:dt archive_reason?:s plans:ao rules:ao enrolled_count:i allowed_actions:a", "LCRU", "archive"),
    # BNF-3 · RN-BNF-03 · Ventanas de inscripción por beneficio o generales, por empresa.
    ("BNF", 5, "benefits.benefits", "/benefit-enrollment-windows", "BenefitEnrollmentWindow", "name:s benefit_id?:id benefit_name?:s legal_entity_id?:id opens_on:d closes_on:d is_open:b status:e(active|archived) allowed_actions:a", "LCRU", "archive"),
    # BNF-3 · BNF-5 · Inscripción con plan, dependientes registrados, aceptación del copago y ventana; aprobar, rechazar y terminar son acciones.
    ("BNF", 5, "benefits.enrollments", "/benefit-enrollments", "BenefitEnrollment", "benefit_id:id benefit_name:s benefit_category:s is_legal:b usage_instructions?:s employment_id:id employee_code?:s person_name?:s benefit_plan_id?:id plan_name?:s status:e(requested|active|rejected|ended|cancelled) starts_on:d ends_on?:d cost_employee?:m cost_employer!?:m cost_accepted_at?:dt cost_acceptance_text?:s outside_window:b life_event?:e(hire|birth|marriage|other) exception_reason?:s dependents:ao decided_at?:dt decision_reason?:s end_reason?:s ended_by?:e(manual|eligibility|termination) has_payroll_effect:b allowed_actions:a", "LCR", "approve reject end"),
    # ---------- Fase 6 ----------
    ("ENC", 6, "engagement.surveys", "/surveys", "Survey", "title:s kind:e(climate|engagement|onboarding|exit|pulse|enps|custom) description?:s is_anonymous:b min_responses_per_segment:i version:i previous_version_id?:id survey_template_id?:id template_code?:s dimensions?:a languages?:a opens_at?:dt closes_at?:dt reminder_every_days?:i min_participation_pct?:s delivery:e(manual|automatic) trigger:e(none|hire_milestone|exit) trigger_day_offset?:i recurrence:e(none|weekly|monthly|quarterly) legal_entity_id?:id status:e(draft|scheduled|open|closed|results_published|archived) questions?:ao audiences?:ao participation?:j launched_at?:dt closed_at?:dt results_published_at?:dt archived_at?:dt low_participation_note?:s allowed_actions?:a", "LCRU", "launch close"),
    ("ENC", 6, "engagement.action_plans", "/action-plans", "ActionPlan", "survey_id:id survey_title?:s org_unit_id?:id org_unit_name?:s title:s description?:s dimension:s baseline_score?:s current_score?:s owner_user_id?:id owner_name?:s due_on?:d progress:i status:e(draft|active|completed|cancelled) items?:ao overdue?:b activated_at?:dt completed_at?:dt cancelled_reason?:s allowed_actions?:a", "LCRU", "complete"),
    # CIN-1 a CIN-4 · Publicaciones con revisión, programación, vigencia y versión (RN-CIN-05, RN-CIN-06); segmento resuelto al consultar (RN-CIN-01, RN-CIN-03); lectura obligatoria (RN-CIN-02) y eventos con inscripción.
    ("CIN", 6, "engagement.announcements", "/announcements", "Announcement", "title:s body?:s kind:e(news|announcement|event|policy|birthday|anniversary) status:e(draft|in_review|scheduled|published|archived) requires_read_confirmation:b is_pinned:b allow_comments:b publish_at?:dt expires_at?:dt published_at?:dt archived_at?:dt version:i previous_post_id?:id author_user_id?:id author_name?:s team_only:b channels:a attachment_file_ids:a cover_file_id?:id audience_all:b audience:ao audience_size?:i review_comment?:s is_automatic:b event?:j my_read_at?:dt my_confirmed_at?:dt reads?:j allowed_actions:a", "LCRU", "publish archive"),
    ("CIN", 6, "engagement.announcements", "/company-events", "CompanyEvent", "title:s post_id?:id starts_at:dt ends_at?:dt all_day:b location_text?:s status:e(scheduled|cancelled) registration_required:b capacity?:i registration_closes_at?:dt registered_count:i my_registration_status?:e(registered|cancelled|attended|no_show) can_register:b", "LR", ""),
    ("CIN", 6, "engagement.announcements", "/celebration-templates", "CelebrationTemplate", "kind:e(birthday|anniversary) title_template:s body_template:s is_active:b variables:a", "LR", ""),
    # REC-2 · REC-3 · Reconocimiento con valor, insignia y mensaje a una o varias personas; muro con reacciones, comentarios y moderación (ocultar con motivo).
    ("REC", 6, "engagement.recognitions", "/recognitions", "Recognition", "giver_user_id:id giver_name?:s giver_employment_id?:id company_value_id?:id company_value?:j recognition_badge_id?:id badge?:j message:s visibility:e(public|team|private) legal_entity_id?:id recipients:ao reactions:j my_reactions:a comments:ao status:e(visible|hidden) hidden_at?:dt hidden_reason?:s allowed_actions:a", "LCR", "hide"),
    # ESS-5 · Solicitudes a RRHH desde el portal (ME-31); la mesa de ayuda (HSD, fase 6) suma colas, SLA por categoría y base de conocimiento.
    ("ESS", 1, "helpdesk.tickets", "/tickets", "Ticket", "number:s category_id:id category_name?:s employment_id?:id person_name?:s requester_user_id:id requester_name?:s subject:s description?:s status:e(new|in_progress|waiting_info|resolved|closed|cancelled) priority:e(low|normal|high|urgent) assignee_user_id?:id assignee_name?:s assignee_role_id?:id first_response_due_at?:dt resolution_due_at?:dt first_responded_at?:dt resolved_at?:dt closed_at?:dt overdue?:b channel:e(portal|email|whatsapp|ai_assistant) messages?:ao allowed_actions:a version:i queue_id?:id queue_name?:s form_data?:ao parent_ticket_id?:id parent_number?:s sla_state?:e(none|on_track|at_risk|breached|paused|met) sla_paused?:b first_response_breached?:b resolution_breached?:b escalated_at?:dt satisfaction_rating?:i satisfaction_comment?:s satisfaction_rated_at?:dt can_rate?:b can_follow_up?:b articles?:ao follow_ups?:ao", "LCRU", "assign request-info resolve close reopen"),
    # ---------- Fase 7 ----------
    ("SST", 7, "sst.incidents", "/sst/incidents", "SstIncident", "number:s kind:e(work_accident|dangerous_incident|incident|occupational_disease) severity?:s legal_entity_id:id site_id?:id site_name?:s occurred_at:dt location?:s description:s immediate_actions?:s affected_count?:i lost_days?:i is_anonymous_report:b reported_by_user_id?:id reported_by_name?:s authority_due_at?:dt reported_to_authority_at?:dt authority_reference?:s discard_reason?:s closing_notes?:s investigation_lead_user_id?:id retention_until?:d people?:ao investigation?:j corrective_actions?:ao files?:ao injury_details!?:ao status:e(reported|classified|under_investigation|actions_in_progress|closed|dismissed) allowed_actions:a", "LCRU", ""),
    ("SST", 7, "sst.risks", "/sst/risk-matrices", "RiskMatrix", "legal_entity_id:id site_id?:id site_name?:s org_unit_id?:id title:s version:i replaces_matrix_id?:id approved_on?:d approved_by_user_id?:id superseded_at?:dt status:e(draft|approved|superseded) items_count:i allowed_actions:a methodology?:j items?:ao", "LCRU", ""),
    ("SST", 7, "sst.inspections", "/sst/inspections", "SstInspection", "legal_entity_id:id site_id?:id site_name?:s kind:e(planned|unplanned|safety_equipment|emergency) inspected_on:d inspector_user_id?:id inspector_name?:s area?:s sst_checklist_template_id?:id result_summary?:s completed_at?:dt cancel_reason?:s findings_count:i status:e(scheduled|done|cancelled) allowed_actions:a checklist?:ao findings?:ao", "LCRU", ""),
    ("SST", 7, "sst.inspections", "/sst/checklist-templates", "SstChecklistTemplate", "name:s inspection_kind:e(planned|unplanned|safety_equipment|emergency) items:ao status:e(active|archived)", "LCRU", ""),
    ("SST", 7, "sst.medical_exams", "/sst/medical-exams", "MedicalExam", "employment_id:id person_name?:s kind:e(pre_employment|periodic|exit|return_to_work|special) exam_on:d provider?:s status:e(scheduled|done|cancelled) next_exam_on?:d retention_until?:d delivered_to_worker_at?:dt aptitude!?:s restrictions!?:s results_file_id!?:id clinical_notes!?:s", "LCRU", ""),
    ("SST", 7, "sst.inspections", "/sst/trainings", "SstTraining", "legal_entity_id:id site_id?:id topic:s kind:e(induction|specific|general|emergency) mandatory:b planned_on?:d held_on?:d hours?:s trainer?:s course_id?:id sst_program_activity_id?:id attended_count:i status:e(planned|held|cancelled) attendees?:ao", "LCRU", ""),
    ("SST", 7, "sst.committees", "/sst/committees", "SstCommittee", "legal_entity_id:id site_id?:id kind:e(committee|subcommittee|supervisor) term_start:d term_end?:d term_expired:b status:e(in_election|active|expired) members_count:i employer_members:i worker_members:i parity_ok:b vacancies_proposed:i members?:ao", "LCRU", ""),
    ("SST", 7, "sst.elections", "/sst/elections", "SstElection", "legal_entity_id:id site_id?:id body_kind:e(committee|subcommittee|supervisor) headcount_at_start:i total_members:i worker_seats:i convened_by?:s voting_mode?:s election_date?:d nominations_close_on?:d stage_deadlines:j outgoing_committee_id?:id resulting_committee_id?:id votes_cast?:i installed_on?:d annul_reason?:s status:e(planned|notified|called|board_formed|nominations|candidates_published|voting|counted|proclaimed|installed|annulled) allowed_actions:a board?:ao candidates?:ao roll_size?:i ledger?:ao", "LCR", "communicate call form-board open-nominations publish-candidates open-voting count proclaim install annul"),
    ("SST", 7, "sst.committee_meetings", "/sst/committee-meetings", "SstCommitteeMeeting", "sst_committee_id:id held_on:d kind:e(ordinary|extraordinary) agenda?:s called_on?:d quorum_required?:i quorum_present?:i rescheduled_from_meeting_id?:id rescheduled_meeting_id?:id minutes_hash?:s minutes_ledger_entry_id?:id cancel_reason?:s status:e(scheduled|called|held|no_quorum|minutes_drafted|minutes_signed|cancelled) allowed_actions:a minutes_text?:s agreements?:ao attendees?:ao", "LCRU", "call record-session record-no-quorum draft-minutes sign-minutes cancel"),
    ("SST", 7, "sst.corrective_actions", "/sst/corrective-actions", "CorrectiveAction", "source_type:e(sst_incident|sst_inspection|sst_audit|agent_monitoring|other) source_id:id kind:e(corrective|preventive) description:s legal_entity_id?:id responsible_user_id?:id responsible_name?:s due_on?:d completed_on?:d evidence_file_id?:id verified_by_user_id?:id verification_notes?:s discard_reason?:s escalated:b hr_task_id?:id status:e(open|in_progress|done|verified|overdue|cancelled) allowed_actions:a", "LCRU", ""),
    ("DEN", 7, "grievances.cases", "/grievances", "Grievance", "number:s channel_id:id channel_name:s legal_entity_id?:id category:e(sexual_harassment|workplace_harassment|discrimination|fraud|corruption|safety|ethics|retaliation|other) anonymous:b received_by_third_party:b status:e(received|admitted|under_investigation|report_issued|resolved|closed|dismissed) severity?:e(low|medium|high|critical) procedure_stage?:e(received|referred_to_committee|investigating|report_issued|decided|closed) harassment_committee_id?:id received_on:d admitted_on?:d report_on?:d decided_on?:d resolved_on?:d closed_on?:d outcome?:e(substantiated|partially_substantiated|unsubstantiated|redirected) description!:s incident_period?:s location!?:s involved_people!?:j reporter!?:j report!?:s decision!?:s resolution!?:s dismissal_reason!?:s investigators:ao deadlines:ao protection_measures!?:ao authority_communications:ao events!?:ao attachments!?:ao allowed_actions:a", "LR", "admit dismiss assign add-protection-measure offer-care refer-to-committee start-investigation issue-report decide resolve close"),
    ("DEN", 7, "grievances.harassment_committees", "/harassment-committees", "HarassmentCommittee", "legal_entity_id:id legal_entity_name:s site_id?:id kind:e(committee|delegate) members:ao term_start:d term_end?:d status:e(active|inactive) composition_issues:a", "LCRU", ""),
    ("DIS", 7, "discipline.cases", "/disciplinary-cases", "DisciplinaryCase", "number:s employment_id:id employee_name:s kind:e(misconduct|performance|attendance|policy_violation|other) fault_type_id?:id fault_type_name?:s severity?:e(minor|serious|very_serious) internal_rule_reference?:s incident_on?:d opened_on:d origin:e(hr|manager_report|grievance) status:e(open|charges_notified|awaiting_defense|under_review|decided|sanctioned|closed|dismissed) owner_user_id?:id charge_notified_on?:d charge_notification_method?:e(e_signature|physical_receipt) charge_document_id?:id defense_due_on?:d defense_submitted_on?:d defense_submitted_by?:e(employee|hr|none) decided_on?:d measure_notified_on?:d closed_on?:d facts!:s source_conclusion!?:s statement!?:s decision!?:s measure!?:j events!?:ao allowed_actions:a", "LCRU", "notify record-statement resolve close"),
    # ACT-1 · Categorías de activos (equipo, licencia, uniforme, tarjeta, vehículo) e inventario con ME-34; el valor de compra es sensible.
    ("ACT", 7, "assets.assets", "/asset-categories", "AssetCategory", "code:s name:s kind:e(equipment|software_license|uniform|card|vehicle|other) requires_return?:b assets_count?:i", "LCRU", ""),
    ("ACT", 7, "assets.assets", "/assets", "Asset", "code?:s label?:s name:s asset_category_id:id category_name?:s category_kind?:s serial_number?:s brand?:s model?:s site_id?:id site_name?:s legal_entity_id?:id purchased_on?:d purchase_value!?:m warranty_until?:d license_expires_on?:d notes?:s status_reason?:s status_changed_on?:d current_assignment?:j status:e(available|assigned|maintenance|lost|retired) allowed_actions?:a", "LCRU", "assign return send-to-maintenance report-lost retire"),
    # ACT-5 · Entrega de EPP con elementos, tallas y vencimiento; la firma (portal, móvil o kiosko con documento) es una acción.
    ("ACT", 7, "assets.ppe_deliveries", "/ppe-deliveries", "PpeDelivery", "employment_id:id person_name?:s employee_code?:s delivered_on:d site_id?:id items:ao signed_at?:dt signature_channel?:e(web|mobile|kiosk) notes?:s status:e(draft|delivered|signed)", "LCR", "sign"),
    # GAS-2 · Políticas con vigencia, moneda, topes por categoría, puesto, nivel y destino y manejo del exceso (RN-GAS-02).
    ("GAS", 7, "expenses.policies", "/expense-policies", "ExpensePolicy", "name:s legal_entity_id?:id currency:s receipt_required_above?:m submission_deadline_days?:i settlement_deadline_days?:i excess_handling?:e(justify|cap) valid_from:d valid_to?:d limits?:ao status:e(active|archived) allowed_actions?:a", "LCRU", "archive"),
    # GAS-1 · GAS-3 · Informe de gastos con alertas de política (ME-32); enviar, aprobar (jefe), rechazar y pagar son acciones.
    ("GAS", 7, "expenses.reports", "/expense-reports", "ExpenseReport", "number?:s title:s employment_id:id employee_name?:s currency:s total?:m reimbursable?:m expense_policy_id?:id travel_advance_id?:id advance?:m cost_center_id?:id submitted_at?:dt manager_decided_at?:dt finance_decided_at?:dt observation?:s decision_reason?:s payment_channel?:e(treasury|payroll) paid_on?:d payroll_payment_batch_id?:id journal_entry_id?:id alerts?:j items_count?:i items?:ao status:e(draft|submitted|manager_approved|finance_approved|observed|rejected|paid|cancelled) allowed_actions?:a", "LCRU", "submit approve reject mark-paid"),
    # GAS-4 · GAS-5 · Anticipo de viáticos (ME-33) con monto sugerido, plazo de rendición y saldo.
    ("GAS", 7, "expenses.advances", "/travel-advances", "TravelAdvance", "employment_id:id employee_name?:s amount:m currency?:s travel_request_id?:id purpose:s destination:s destination_zone?:s starts_on:d ends_on:d days?:i suggested?:m paid_on?:d due_on?:d settled?:m balance?:m settlement_outcome?:e(return_to_company|reimburse_employee|none) deduction_authorized_at?:dt expense_report_id?:id closed_at?:dt status:e(requested|approved|rejected|paid|pending_settlement|overdue|settled|closed) allowed_actions?:a", "LCR", "approve reject"),
    ("CUM", 7, "compliance.obligations", "/compliance/obligations", "ComplianceObligation", "legal_entity_id:id legal_entity_name:s site_id?:id template_code?:s obligation_key:s name:s legal_basis?:s frequency?:s evidence_hint?:s applies?:b applicability_explanation?:s status:e(compliant|at_risk|non_compliant|not_applicable|unknown) status_explanation?:s evaluation_data?:j missing_data?:a responsible_user_id?:id responsible_name?:s due_on?:d next_review_on?:d notes?:s last_checked_at?:dt status_changed_at?:dt evidences?:ao history?:ao", "LRU", "attach-evidence reevaluate"),
    ("CUM", 7, "compliance.inspection_files", "/compliance/inspection-files", "InspectionFile", "legal_entity_id:id legal_entity_name:s title:s period_from:d period_to:d status:e(building|ready|exported|failed) employment_ids:a withheld_sections:a items_count:i missing_count:i manifest_sha256?:s package_sha256?:s generated_by_user_id?:id generated_by_name?:s generated_at?:dt items?:ao", "LCR", ""),
    ("CUM", 7, "compliance.notices", "/compliance/sunafil-notices", "SunafilNotice", "legal_entity_id:id legal_entity_name:s authority:e(sunafil|mtpe|sunat|other) notice_reference:s notice_kind?:s subject?:s deposited_at?:dt received_on:d effective_on?:d due_on?:d business_days_left?:i response_days?:i response_day_kind?:e(business|calendar) responsible_user_id?:id responsible_name?:s document_id?:id response_document_id?:id receipt_document_id?:id answered_at?:dt closed_at?:dt close_reason?:s status:e(new|assigned|in_preparation|answered|overdue|archived) allowed_actions:a", "LCRU", "assign answer close"),
    ("CUM", 7, "compliance.ledger", "/compliance/ledger-entries", "ComplianceLedgerEntry", "chain_key:s seq:i entry_type:s subject_type:s subject_id:id payload!:j payload_hash:s prev_hash:s entry_hash:s actor_kind:e(user|system|anonymous_reporter|committee) actor_user_id?:id actor_name?:s occurred_at:dt recorded_at:dt timestamp_authority?:s", "LR", ""),
    ("CUM", 7, "compliance.deadlines", "/compliance/deadlines", "ComplianceDeadline", "legal_entity_id:id subject_type:s subject_id:id deadline_code:s parameter_code:s parameter_value:n day_kind:e(business|calendar|hours) starts_at:dt due_at:dt met_at?:dt responsible_user_id?:id status:e(running|met|met_late|overdue|cancelled)", "LR", ""),
    ("CUM", 7, "compliance.authority_communications", "/compliance/authority-communications", "AuthorityCommunication", "legal_entity_id:id authority:e(mtpe|sunafil|sunat|essalud|other) subject_type:s subject_id:id kind:s due_at?:dt sent_at?:dt receipt_reference?:s receipt_document_id?:id status:e(pending|sent|acknowledged|overdue|not_required)", "LRU", "mark-sent"),
    ("CUM", 7, "compliance.evidence_exports", "/compliance/evidence-exports", "EvidenceExport", "subject_type:e(obligation|mailbox_notice|inspection_file) subject_id:id purpose:s requested_by_user_id:id requested_by_name?:s manifest_sha256:s package_file_id?:id package_sha256?:s chain_key?:s entries:i includes_content:b chain_heads:j", "LCR", ""),
    ("PRI", 7, "privacy.consents", "/privacy/consents", "Consent", "person_id?:id candidate_id?:id subject_name?:s processing_purpose_id:id purpose_code:s purpose_name:s consent_text_id?:id version:s text_hash:s status:e(granted|revoked|expired) granted_at:dt revoked_at?:dt revoke_reason?:s channel:s allowed_actions:a", "LR", ""),
    ("PRI", 7, "privacy.subject_requests", "/privacy/subject-requests", "SubjectRequest", "person_id?:id candidate_id?:id legal_entity_id?:id requester_name?:s requester_contact?:s kind:e(access|rectification|cancellation|opposition|portability|information) description?:s channel:e(portal|public_form|email|paper) received_on:d due_on:d due_basis:e(legal|internal) days_left?:i overdue:b status:e(received|verifying_identity|identity_verified|in_progress|answered|rejected|closed) assignee_user_id?:id identity_verified_at?:dt resolution?:s rejection_reason?:s retained_parts?:s export_file_id?:id answered_on?:d allowed_actions:a", "LCRU", "resolve reject"),
    ("PRI", 7, "privacy.incidents", "/privacy/incidents", "PrivacyIncident", "legal_entity_id?:id title:s description:s data_categories:a affected_count?:i severity?:e(low|medium|high) detected_at:dt notification_due_at:dt hours_left?:n overdue:b containment?:s measures?:s authority_notified_at?:dt subjects_notified_at?:dt notification_reference?:s notification_receipt_file_id?:id status:e(detected|assessing|contained|notified|closed) owner_user_id?:id allowed_actions:a", "LCRU", "contain mark-notified close"),
    ("PRI", 7, "privacy.retention_policies", "/privacy/retention-policies", "RetentionPolicy", "code:s name:s entity_type:e(candidate|former_employee_contact) data_category?:s retention_years:n retention_parameter_code?:s start_event:e(creation|termination|closing|last_activity) action:e(delete|anonymize|archive) legal_basis?:s status:e(active|retired) requires_approval:b last_run?:j allowed_actions:a", "LCRU", ""),
    ("SIN", 7, "unions.unions", "/unions", "Union", "legal_entity_id:id legal_entity_name:s name:s registry_number?:s kind:e(company|industry|federation) dues_calculation:e(fixed|percentage) dues_amount?:m dues_percentage?:s dues_concept_id?:id status:e(active|inactive) allowed_actions:a agreements?:ao", "LCRU", "archive"),
    ("SIN", 7, "unions.memberships", "/union-memberships", "UnionMembership", "union_id!:id union_name:s employment_id!:id person_id:id employee_code?:s employee_name:s is_representative:b representative_role?:s dues_authorized:b authorization_document_id?:id valid_from:d valid_to?:d end_reason?:s state:e(current|future|ended)", "LCRU", ""),
    ("SIN", 7, "unions.agreements", "/collective-agreements", "CollectiveAgreement", "union_id:id union_name:s legal_entity_id:id title:s signed_on?:d valid_from:d valid_to?:d coverage:e(members_only|all_workers) scope_filters?:j document_id?:id status:e(negotiating|active|expired) expiry_notified_on?:d continuity_decision?:e(new_agreement|extended_by_agreement|ended) continuity_note?:s allowed_actions:a clauses?:ao", "LCRU", "activate"),
    # ---------- Fase 8 ----------
    ("ANA", 8, "analytics.dashboards", "/dashboards", "Dashboard", "name:s owner_user_id?:id owner_name?:s role_id?:id role_code?:s is_default:b is_shared:b layout?:j widgets:ao can_edit:b", "LCRUD", ""),
    ("RPT", 8, "reports.reports", "/reports", "Report", "name:s description?:s kind:e(predefined|custom) source:s fields:a filters?:ao group_by?:a metrics?:ao visualization:e(table|bar|line|donut) owner_user_id?:id owner_name?:s is_owner:b is_shared:b contains_sensitive:b can_edit:b is_favorite:b shares?:ao schedules?:ao", "LCRUD", ""),
    ("RPT", 0, "reports.exports", "/exports", "ExportJob", "resource:s format:e(csv|xlsx|pdf) filters:j row_count?:i contains_sensitive?:b requested_by_user_id?:id requested_by_name?:s file_id?:id download_url?:s download_count?:i expires_at?:dt error?:s created_at?:dt status:e(queued|running|completed|failed|expired)", "LCR", ""),
    # ALE-1 · ALE-2 · Reglas de alerta: las del catálogo se registran solas; el umbral de una regla del catálogo es su parámetro con vigencia (threshold.value); las propias parten de un evaluador del catálogo.
    ("ALE", 8, "alerts.rules", "/alert-rules", "AlertRule", "key:s name:s description?:s evaluator:s module_code?:s severity:e(info|warning|critical) threshold_parameter_code?:s threshold?:j params:j audience:j is_system:b is_estimate:b status:e(active|paused) last_evaluated_at?:dt allowed_actions:a", "LCRU", "pause resume"),
    # ALE-1 · ALE-3 · Alerta explicada por alcance: explicación obligatoria, registros visibles para el usuario (records), factores y rótulo de estimación (RN-ALE-06); posponer (days, con tope alertas.max_posposiciones: 409 snooze_limit_reached), descartar (reason obligatorio) y resolver (note) son acciones.
    ("ALE", 8, "alerts.alerts", "/alerts", "Alert", "rule_id:id rule_key:s title:s explanation:s factors:j records:ao records_partial:b subject_type?:s subject_id?:id severity:e(info|warning|critical) is_estimate:b assigned_to_user_id?:id assigned_to_name?:s snoozed_until?:dt snooze_count:i dismiss_reason?:s resolution?:s feedback_useful?:b raised_at:dt status:e(open|acknowledged|snoozed|resolved|dismissed|expired) allowed_actions:a", "LR", "snooze dismiss resolve"),
    ("IAR", 8, "ai.conversations", "/ai/conversations", "AiConversation", "title?:s user_id:id messages:j", "LCR", "send-message"),
    ("IAR", 8, "ai.usage_logs", "/ai/usage-logs", "AiUsageLog", "user_id?:id user_name?:s use_case:s provider?:s model?:s data_scopes:a input_tokens?:i output_tokens?:i was_blocked:b block_reason?:s citations:a content_purged:b occurred_at:dt", "LR", ""),
    ("IAR", 8, "ai.use_case_settings", "/ai/use-case-settings", "AiUseCaseSetting", "use_case:s enabled:b role_ids:a question_limit?:i limit_period:e(day|week|month) notice?:s plan_allows:b", "LRU", ""),
    # ---------- Fase 9 ----------
    # API-4 · El secreto de firma (secret) viaja solo al crear y al rotar; después, solo secret_hint.
    ("API", 9, "integrations.webhooks", "/webhook-endpoints", "WebhookEndpoint", "name:s url:s events:a api_version:s secret?:s secret_hint:s status:e(active|paused|failing) allowed_actions?:a failure_count:i last_success_at?:dt last_failure_at?:dt created_at?:dt last_test?:j", "LCRUD", "rotate-secret test pause resume"),
    ("API", 9, "integrations.webhook_deliveries", "/webhook-deliveries", "WebhookDelivery", "endpoint_id:id event:s event_id?:id attempts:i response_code?:i response_body?:s duration_ms?:i next_attempt_at?:dt delivered_at?:dt status:e(pending|delivered|failed|exhausted) payload?:j created_at?:dt", "LR", "retry"),
    # INT-1 · Integración instalada: credenciales cifradas que no vuelven (credentials solo de entrada; credential_keys lista las guardadas); activar, pausar, probar, sincronizar (resource opcional) y desconectar son acciones; RN-INT-06 pausa tras integraciones.fallos_para_pausar fallos seguidos.
    ("INT", 9, "integrations.connections", "/integrations", "IntegrationConnection", "connector_code:s connector_name?:s category?:s name:s legal_entity_id?:id config?:j credentials?:j credential_keys:a use_fake_adapter:b status:e(draft|active|error|paused) health:e(ok|degraded|down|unknown) consecutive_failures:i last_sync_at?:dt last_error?:s last_test_at?:dt last_test_ok?:b paused_reason?:s reads?:a writes?:a resources?:a last_runs?:ao allowed_actions:a", "LCRU", "test activate pause sync disconnect"),
    # INT-5 · Conexión SSO por SAML u OIDC: dominios que obligan SSO (enforced), aprovisionamiento con rol por defecto o por grupo (group_role_map: grupo → role_id; RN-INT-08: después los roles se administran en GestiaHR); client_secret solo de entrada.
    ("INT", 9, "integrations.sso", "/sso-connections", "SsoConnection", "name:s protocol:e(saml|oidc) issuer?:s metadata_url?:s client_id?:s client_secret?:s has_client_secret:b certificate?:s domains:a enforced:b auto_provision:b default_role_id?:id group_role_map?:j status:e(draft|active|inactive) last_directory_sync_at?:dt users_count?:i allowed_actions:a", "LCRU", "activate deactivate sync-directory"),
]

# Operaciones que no son CRUD: (épica, fase, método, ruta, permiso|None, resumen, público)
EXTRA = [
    # EST-1 a EST-5 · Modo estudio contable. La consola corre en la organización del estudio y lee cada cliente dentro de su propia organización.
    ("EST", 9, "get", "/partner/clients", "partner.clients.view", "EST-1 · Cartera del estudio: organizaciones que lo autorizaron con su vigencia, acceso (activo o revocado) y, del cliente, solo estados, conteos y fechas (dotación, periodo y estado de planilla, declaraciones pendientes, próximo vencimiento, semáforo de cumplimiento; RN-EST-05)", False),
    ("EST", 9, "post", "/partner/clients", "partner.clients.create", "EST-2 · Crear una organización cliente con las plantillas del país del estudio y la delegación al estudio ya registrada; 409 partner_client_limit si supera estudio.max_clientes (RN-EST-07)", False),
    ("EST", 9, "get", "/partner/clients/{id}", "partner.clients.view", "EST-1 · Ficha de un cliente de la cartera (id = organización); 404 si no autorizó al estudio", False),
    ("EST", 9, "post", "/partner/clients/{id}/enter", "partner.clients.enter", "EST-1 · Cambio rápido de cliente: enlace de un solo uso (entry_url, vence en estudio.ingreso_minutos) para entrar a la organización cliente con el rol y el alcance que ella delegó; 403 partner_access_revoked si ya revocó (RN-EST-01)", False),
    ("EST", 9, "get", "/partner/payroll-overview", "partner.clients.view", "EST-3 · Planilla de cada cliente por grupo: último periodo regular, estado y fechas, sin montos", False),
    ("EST", 9, "get", "/partner/batch-runs", "partner.clients.view", "EST-3 · Acciones en lote ejecutadas por el estudio con el resultado de cada cliente", False),
    ("EST", 9, "post", "/partner/batch-runs", "partner.clients.run_batch", "EST-3 · Acción en lote sobre varios clientes (open_period, calculate o generate_files del mes AAAA-MM): corre por separado en cada organización con la cuenta delegada y responde el resultado por cliente (RN-EST-03)", False),
    ("EST", 9, "get", "/partner/obligations", "partner.clients.view", "EST-4 · Vencimientos de cumplimiento y declaraciones pendientes de todos los clientes, ordenados por el más próximo; cada elemento trae la organización, la empresa y el enlace a la obligación", False),
    ("EST", 9, "get", "/partner-access", "partner.clients.grant_access", "EST-2 · (Cliente) Estudios con acceso a la organización: rol, empresa, vigencia, personas del estudio que entraron y su último ingreso", False),
    ("EST", 9, "post", "/partner-access", "partner.clients.grant_access", "EST-2 · (Cliente) Otorgar acceso a un estudio por su RUC con un rol y, opcionalmente, una sola empresa; 409 si ya tiene acceso vigente o si el estudio no tiene cupo (RN-EST-07)", False),
    ("EST", 9, "post", "/partner-access/{id}/revoke", "partner.clients.grant_access", "EST-2 · (Cliente) Revocar el acceso del estudio: termina de inmediato (cuentas desactivadas, sesiones y enlaces cerrados) y los datos quedan en la organización (RN-EST-02); 409 invalid_transition si ya estaba revocado", False),
    ("EST", 9, "get", "/partner-portal/periods", "partner.portal.approve_payroll", "EST-5 · (Cliente) Periodos de planilla con el estado de la aprobación de la empresa cliente", False),
    ("EST", 9, "post", "/payroll-periods/{id}/client-approval", "partner.portal.approve_payroll", "EST-5 · (Cliente) Aprobar o devolver la planilla del periodo preparada por el estudio; queda registrada y, con estudio.aprobacion_cliente_obligatoria, el cierre la exige (409 client_approval_required). Aprueba una persona distinta de quien calculó y nunca una cuenta del estudio (RN-EST-04)", False),
    ("EST", 9, "post", "/auth/partner/enter", None, "EST-1 · Ingresar a la organización cliente con el enlace de un solo uso de la consola del estudio: abre una sesión de la cuenta delegada que vence sola (estudio.sesion_horas); 422 partner_link_invalid si el enlace no vale o la empresa revocó el acceso", True),
    # PAI-1 a PAI-4 · Paquetes de país.
    ("PAI", 9, "get", "/country-packs", "platform.country_packs.view", "PAI-1 · Paquetes de país disponibles (contrato del paquete: código, país, versión semántica, fecha, partes, norma de cada regla, por validar) y en qué empresas de la organización está activo cada uno", False),
    ("PAI", 9, "get", "/country-packs/{code}", "platform.country_packs.view", "PAI-1 · Detalle de un paquete de país: manifiesto validado, normas por regla, historial de versiones y empresas donde está activo", False),
    ("PAI", 9, "post", "/country-packs/{code}/activate", "platform.country_packs.activate", "PAI-1 · RN-PAI-02 · Activar el paquete para una empresa del mismo país (legal_entity_id): instala lo que falta sin pisar lo editado (RN-PAI-04) y registra la versión; 422 si el país de la empresa no coincide o el manifiesto no cumple el contrato", False),
    ("PAI", 9, "get", "/reports/group-consolidation", "org.legal_entities.view_consolidated", "PAI-4 · Consolidado del grupo por empresa: país, paquete activo, dotación y costo de la última planilla cerrada convertido a la moneda de reporte, con el tipo de cambio y su fecha (CFG-7); el costo solo viaja con permiso de planilla", False),
    # CIN-1 a CIN-4 · Comunicación interna.
    ("CIN", 6, "post", "/announcements/{id}/submit", "engagement.announcements.view", "CIN-1 · RN-CIN-05 · Enviar a revisión un borrador propio (los roles de comunicaciones.roles_con_aprobacion no publican sin aprobación)", False),
    ("CIN", 6, "post", "/announcements/{id}/approve", "engagement.announcements.publish", "CIN-1 · RN-CIN-05 · Aprobar una publicación en revisión: se publica o queda programada para su fecha (comment)", False),
    ("CIN", 6, "post", "/announcements/{id}/return", "engagement.announcements.publish", "CIN-1 · RN-CIN-05 · Devolver al autor una publicación en revisión con motivo (reason)", False),
    ("CIN", 6, "post", "/announcements/{id}/revise", "engagement.announcements.update", "CIN-1 · RN-CIN-06 · Crear una nueva versión en borrador de una publicación publicada; al publicarla, la anterior se archiva y la lectura obligatoria se pide de nuevo", False),
    ("CIN", 6, "post", "/announcements/{id}/read", "engagement.announcements.view", "CIN-3 · Marcar como leída una publicación de mi segmento (una sola vez; queda la fecha)", False),
    ("CIN", 6, "post", "/announcements/{id}/acknowledge", "engagement.announcements.acknowledge", "CIN-3 · RN-CIN-02 · Confirmar la lectura de un comunicado obligatorio de mi segmento: guarda fecha, hora y medio (via: web o mobile)", False),
    ("CIN", 6, "get", "/announcements/{id}/reads", "engagement.announcements.view_reads", "CIN-3 · Seguimiento de lectura: destinatarios con fecha de lectura, confirmación y medio, y quién falta (filter[state]=read|confirmed|pending)", False),
    ("CIN", 6, "post", "/announcements/{id}/remind", "engagement.announcements.publish", "CIN-3 · Recordar a quienes aún no confirman un comunicado obligatorio publicado", False),
    ("CIN", 6, "post", "/announcements/{id}/acknowledgements", "engagement.announcements.publish", "CIN-3 · Registrar una confirmación hecha en kiosko o en físico con cargo (employment_id, via: kiosk o paper)", False),
    ("CIN", 6, "post", "/announcement-audience/preview", "engagement.announcements.view", "CIN-2 · Tamaño de la audiencia con los datos vigentes antes de publicar (audience_all, audience[{legal_entity_id, site_id, org_unit_id, include_subunits, job_profile_id, manager_employment_id, employment_id}])", False),
    ("CIN", 6, "get", "/team-announcements", "engagement.announcements.create_for_team", "CIN-2 · Publicaciones a mi equipo que redacté", False),
    ("CIN", 6, "post", "/team-announcements", "engagement.announcements.create_for_team", "CIN-2 · Redactar una publicación solo para mi equipo (el segmento es siempre mi equipo; pasa por revisión si mi rol la requiere)", False),
    ("CIN", 6, "patch", "/team-announcements/{id}", "engagement.announcements.create_for_team", "CIN-2 · Editar mi publicación al equipo mientras está en borrador o devuelta", False),
    ("CIN", 6, "get", "/me/announcements", "engagement.announcements.view", "CIN-1 · CIN-2 · Muro de comunicaciones: lo publicado y vigente dirigido a mi segmento, con los fijados primero y mi estado de lectura (filter[kind], filter[pending]=1)", False),
    ("CIN", 6, "get", "/celebrations", "engagement.announcements.view", "CIN-4 · RN-CIN-04 · Cumpleaños (solo el día, de quienes lo muestran) y aniversarios de ingreso entre dos fechas (from, to)", False),
    ("CIN", 6, "get", "/me/celebration-preferences", "engagement.announcements.view", "CIN-4 · RN-CIN-04 · Si muestro mi cumpleaños (y el valor por defecto de la organización)", False),
    ("CIN", 6, "put", "/me/celebration-preferences", "engagement.announcements.view", "CIN-4 · RN-CIN-04 · Mostrar u ocultar mi cumpleaños (show_birthday)", False),
    ("CIN", 6, "put", "/celebration-templates/{id}", "engagement.announcements.update", "CIN-4 · Editar la plantilla de la publicación automática (title_template, body_template, is_active; variables {nombre}, {anios}, {empresa})", False),
    ("CIN", 6, "post", "/company-events/{id}/register", "engagement.announcements.view", "CIN-4 · Inscribirme en un evento de mi segmento con inscripción abierta (409 si no hay cupo o ya cerró)", False),
    ("CIN", 6, "post", "/company-events/{id}/cancel-registration", "engagement.announcements.view", "CIN-4 · Cancelar mi inscripción antes del inicio del evento", False),
    ("CIN", 6, "get", "/company-events/{id}/registrations", "engagement.announcements.manage_events", "CIN-4 · Inscritos y asistencia del evento", False),
    ("CIN", 6, "post", "/company-events/{id}/attendance", "engagement.announcements.manage_events", "CIN-4 · Registrar la asistencia (items[{user_id, attended}])", False),
    ("CIN", 6, "post", "/company-events/{id}/cancel", "engagement.announcements.manage_events", "CIN-4 · Cancelar el evento con motivo (reason); se avisa a los inscritos", False),
    ("BNF", 5, "post", "/benefits/{id}/restore", "benefits.benefits.archive", "BNF-1 · Restaurar un beneficio archivado; 409 invalid_transition si está activo", False),
    ("BNF", 5, "get", "/benefit-costs", "benefits.benefits.cost.view", "BNF-5 · Costo mensual de beneficios por unidad a una fecha (as_of, legal_entity_id): aporte de la empresa y copago; registra el acceso al dato sensible", False),
    ("BNF", 5, "get", "/employments/{employment_id}/benefit-eligibility", "benefits.benefits.view", "BNF-2 · Beneficios para los que la relación laboral es elegible a una fecha (as_of), con el motivo cuando no lo es", False),
    ("BNF", 5, "get", "/employments/{employment_id}/benefits", "benefits.enrollments.view", "BNF-3 · Inscripciones de la relación laboral (pestaña Beneficios de la ficha)", False),
    ("BNF", 5, "get", "/me/benefits", "benefits.enrollments.view", "BNF-4 · Mis beneficios: activos, solicitudes, historial, disponibles, derechohabientes y si la ventana está abierta", False),
    ("BNF", 5, "post", "/me/benefit-enrollments", "benefits.enrollments.create", "BNF-4 · Inscribirse a un beneficio disponible (benefit_id, benefit_plan_id, dependent_ids, accept_cost, life_event); 409 already_enrolled o capacity_full; 422 not_eligible, outside_enrollment_window o cost_acceptance_required", False),
    ("BNF", 5, "post", "/me/benefit-enrollments/{id}/cancel", "benefits.enrollments.create", "BNF-4 · Anular una solicitud propia pendiente; 409 invalid_transition si ya se decidió", False),
    ("REC", 6, "get", "/company-values", "engagement.recognitions.view", "REC-1 · Valores de la empresa con sus insignias (filter[status]=active|inactive|all)", False),
    ("REC", 6, "post", "/company-values", "engagement.recognitions.configure", "REC-1 · Crear un valor de la empresa (name, description, icon, sort_order)", False),
    ("REC", 6, "patch", "/company-values/{id}", "engagement.recognitions.configure", "REC-1 · Editar un valor de la empresa", False),
    ("REC", 6, "post", "/company-values/{id}/activate", "engagement.recognitions.configure", "REC-1 · Activar un valor; 409 invalid_transition si ya está activo", False),
    ("REC", 6, "post", "/company-values/{id}/deactivate", "engagement.recognitions.configure", "REC-1 · Desactivar un valor sin perder el historial; 409 invalid_transition si ya está inactivo", False),
    ("REC", 6, "get", "/recognition-badges", "engagement.recognitions.view", "REC-1 · Insignias (filter[company_value_id], filter[status])", False),
    ("REC", 6, "post", "/recognition-badges", "engagement.recognitions.configure", "REC-1 · Crear una insignia asociada a un valor activo (company_value_id, name, description, icon)", False),
    ("REC", 6, "patch", "/recognition-badges/{id}", "engagement.recognitions.configure", "REC-1 · Editar una insignia", False),
    ("REC", 6, "post", "/recognition-badges/{id}/activate", "engagement.recognitions.configure", "REC-1 · Activar una insignia; 409 invalid_transition si ya está activa", False),
    ("REC", 6, "post", "/recognition-badges/{id}/deactivate", "engagement.recognitions.configure", "REC-1 · Desactivar una insignia sin perder el historial; 409 invalid_transition si ya está inactiva", False),
    ("REC", 6, "post", "/recognitions/{id}/reactions", "engagement.recognitions.view", "REC-3 · Reaccionar a un reconocimiento visible (kind like|applause|heart); 409 recognition_hidden si está oculto", False),
    ("REC", 6, "delete", "/recognitions/{id}/reactions/{kind}", "engagement.recognitions.view", "REC-3 · Quitar la propia reacción", False),
    ("REC", 6, "post", "/recognitions/{id}/comments", "engagement.recognitions.create", "REC-3 · Comentar un reconocimiento visible (body); 409 recognition_hidden si está oculto", False),
    ("REC", 6, "post", "/recognition-comments/{id}/hide", "engagement.recognitions.hide", "REC-3 · RN-REC-03 · Ocultar un comentario con motivo (reason); 409 invalid_transition si ya está oculto", False),
    ("REC", 6, "get", "/employments/{employment_id}/recognitions", "engagement.recognitions.view", "REC-2 · Reconocimientos recibidos y dados de la relación laboral (pestaña de la ficha); se conservan aunque haya cesado", False),
    ("REC", 6, "get", "/recognition-report", "engagement.recognitions.configure", "REC-4 · Reporte por valor, por unidad (incluidas las que no recibieron), receptores y emisores (from, to, filter[legal_entity_id], filter[site_id]); se exporta con el recurso recognition_report", False),
    # ATS-4 a ATS-9 · Postulación pública con consentimiento, tablero, ficha del candidato, base de talento, movilidad interna, referidos e indicadores.
    ("ATS", 4, "post", "/applications/{id}/start-review", "recruiting.applications.move_stage", "ATS-5 · ME-06 · Iniciar la revisión: la postulación nueva pasa a la primera etapa de revisión de la plantilla de la vacante; queda en su actividad", False),
    ("ATS", 4, "get", "/job-requisitions/{id}/board", "recruiting.applications.view", "ATS-5 · Tablero de la vacante: una columna por etapa de su plantilla con las postulaciones abiertas (días en la etapa, vencidas por plazo, marcadas para revisión) y conteo de descartadas, retiradas y contratadas; incluye el catálogo de motivos de descarte", False),
    ("ATS", 4, "get", "/recruiting-rejection-reasons", "recruiting.applications.view", "ATS-5 · RN-ATS-06 · Catálogo de motivos de descarte de la organización (lista configurable)", False),
    ("ATS", 4, "post", "/candidates/{id}/notes", "recruiting.candidates.view", "ATS-6 · Nota del equipo de selección sobre el candidato (body, is_private): siempre interna, nunca visible para el candidato; la privada solo la ve su autor", False),
    ("ATS", 4, "get", "/talent-search", "recruiting.talent_pools.view", "ATS-7 · Búsqueda en la base de talento: texto completo sobre el CV, el resumen y las habilidades (q) y filtros (skills, tags, location, source, min_years, talent_pool_id); solo candidatos que aceptaron quedarse y dentro de su plazo de conservación (RN-ATS-04)", False),
    ("ATS", 4, "post", "/talent-pools/{id}/members", "recruiting.talent_pools.update", "ATS-7 · Agregar candidatos al grupo (candidate_ids); 422 candidate_not_in_talent_base si alguno no aceptó la base o venció su plazo", False),
    ("ATS", 4, "delete", "/talent-pools/{id}/members/{candidate_id}", "recruiting.talent_pools.update", "ATS-7 · Quitar un candidato del grupo (el candidato no se toca)", False),
    ("ATS", 4, "get", "/job-requisitions/{id}/costs", "recruiting.requisitions.view", "ATS-9 · Costos de reclutamiento de la vacante (avisos, agencia, pruebas)", False),
    ("ATS", 4, "post", "/job-requisitions/{id}/costs", "recruiting.requisitions.update", "ATS-9 · Registrar un costo de reclutamiento (concept, category, amount, incurred_on) para el costo por contratación; queda auditado", False),
    ("ATS", 4, "get", "/recruiting-metrics", "recruiting.requisitions.view", "ATS-9 · Indicadores de reclutamiento desde los movimientos reales del tablero (requisition_id, recruiter_user_id, from, to): tiempo de cobertura, embudo por etapa, fuentes, costo por contratación, por vacante y por reclutador; cada indicador con su definición", False),
    ("ATS", 4, "get", "/me/internal-jobs", "recruiting.referrals.create", "ATS-8 · Vacantes internas abiertas para el colaborador (canal interno publicado), con el estado general de su postulación, la regla de reconocimiento por referidos y el aviso de privacidad", False),
    ("ATS", 4, "post", "/me/internal-jobs/{requisition_id}/apply", "recruiting.referrals.create", "ATS-8 · Postular a una vacante interna desde el portal (consent, consent_version, answers, message): la ficha se enlaza con la persona; el jefe actual se entera solo desde la etapa de la política", False),
    ("ATS", 4, "get", "/me/referrals", "recruiting.referrals.create", "ATS-8 · RN-ATS-10 · Referidos del colaborador con su estado general (recibido, en proceso, contratado o cerrado); nunca etapas, notas ni motivos", False),
    ("ATS", 4, "post", "/me/referrals", "recruiting.referrals.create", "ATS-8 · RN-ATS-10 · Referir a una persona para una vacante abierta (requisition_id, first_name, last_name, email, phone, relationship, note, cv): queda con fuente «referido» y su postulación en «nuevo»", False),
    ("ATS", 4, "post", "/public/careers/jobs/{slug}/applications", None, "ATS-4 · Postular sin cuenta (organización del host): datos del formulario configurable, CV (cv {file_base64, file_name, mime}), respuestas, aceptación del aviso de privacidad vigente (consent, consent_version; RN-ATS-03) y, opcional, quedarse en la base de talento (talent_pool_consent). Protección contra envíos automáticos (form_token, campo trampa website, límite por IP). Confirma la recepción con un enlace de seguimiento. 409 already_applied", True),
    ("ATS", 4, "get", "/public/careers/applications/{token}", None, "ATS-4 · Estado general de la postulación por su enlace de seguimiento (recibida, en revisión, cerrada, contratada o retirada); nunca notas ni etapas internas", True),
    ("ATS", 4, "post", "/public/careers/applications/{token}/withdraw", None, "ATS-4 · ME-06 · El candidato retira su postulación desde su enlace de seguimiento", True),
    # ENT-1 a ENT-6 · Entrevistas, formularios, evaluación y ofertas.
    ("ENT", 4, "get", "/interviewers", "recruiting.interviews.create", "ENT-1 · Usuarios activos que pueden entrevistar, para elegirlos al agendar: hasta 10, solo nombre y código de colaborador, sin exigir la administración de usuarios", False),
    ("ENT", 4, "get", "/offer-templates", "recruiting.offers.create", "ENT-4 · Plantillas de oferta activas, para elegirlas al crear la oferta: solo el nombre, sin exigir la administración de plantillas", False),
    ("ENT", 4, "post", "/interviews/{id}/no-show", "recruiting.interviews.complete", "ENT-1 · El candidato no se presentó a la entrevista agendada (ya empezada): queda como inasistencia y deja de admitir reprogramación", False),
    ("ENT", 4, "get", "/interviews/{id}/consolidation", "recruiting.interviews.view", "ENT-3 · Consolidación de las evaluaciones: por criterio promedio y dispersión (desviación estándar), mínimo y máximo; promedio general y recomendaciones. Solo cuando todos los entrevistadores enviaron su evaluación (complete = false y pendientes si no); un entrevistador que aún no envió la suya no la ve (RN-ENT-01)", False),
    ("ENT", 4, "post", "/scorecard-templates/{id}/publish", "recruiting.scorecard_templates.update", "ENT-2 · Publicar el formulario (exige criterios); si es una versión nueva, retira la anterior y las vacantes que la usaban pasan a esta", False),
    ("ENT", 4, "post", "/scorecard-templates/{id}/retire", "recruiting.scorecard_templates.update", "ENT-2 · Retirar un formulario publicado: deja de ofrecerse para nuevas entrevistas; las ya agendadas conservan el suyo", False),
    ("ENT", 4, "post", "/scorecard-templates/{id}/new-version", "recruiting.scorecard_templates.create", "ENT-2 · Versión nueva en borrador de un formulario publicado, con sus criterios (409 si ya hay un borrador)", False),
    ("ENT", 4, "get", "/job-requisitions/{id}/scorecards", "recruiting.requisitions.view", "ENT-2 · Formulario de entrevista que usa la vacante en cada etapa (tipo de entrevista => formulario)", False),
    ("ENT", 4, "put", "/job-requisitions/{id}/scorecards", "recruiting.requisitions.update", "ENT-2 · Definir el formulario por etapa de la vacante (stages: {hr|technical|panel|cultural|final|other: scorecard_template_id publicado o null}); queda auditado", False),
    ("ENT", 4, "get", "/offers/{id}/preview", "recruiting.offers.view", "ENT-4 · Vista previa de la carta oferta tal como la verá el candidato (body), con los datos que faltan (missing). Lleva el sueldo: exige recruiting.offers.amount.view (403 field_forbidden)", False),
    ("ENT", 4, "post", "/offers/{id}/review", "recruiting.offers.create", "ENT-5 · ME-07 · Enviar la oferta a revisión: la plantilla y sus variables deben estar completas (422 template_incomplete con missing)", False),
    ("ENT", 4, "post", "/offers/{id}/return", "recruiting.offers.approve", "ENT-5 · ME-07 · Devolver la oferta en revisión o en aprobación al borrador con observaciones (reason obligatorio). Con flujo publicado la decisión es del flujo: 409 managed_by_flow", False),
    ("ENT", 4, "post", "/offers/{id}/revise", "recruiting.offers.create", "ENT-5 · RN-ENT-07 · Versión nueva en borrador de una oferta retirada, rechazada o vencida; la anterior se conserva", False),
    ("ENT", 4, "post", "/offers/{id}/hire", "recruiting.applications.hire", "ENT-6 · Contratar al candidato con la oferta aceptada: abre el pre-ingreso (ONB-1) con los datos de la oferta como propuesta de alta, reutiliza a la persona si ya existe con ese documento (document_type, document_number) y emite candidate.hired. Cubierta la vacante, cierra las demás postulaciones con el aviso configurado (reclutamiento.comunicacion_cierre)", False),
    ("ENT", 4, "get", "/public/interview-invitations/{token}", None, "ENT-1 · Enlace del candidato (sin sesión): empresa, puesto, fecha, modalidad, lugar o enlace y nombres de los entrevistadores. 404 si no existe, ya pasó o la entrevista se canceló", True),
    ("ENT", 4, "post", "/public/interview-invitations/{token}/confirm", None, "ENT-1 · El candidato confirma su asistencia desde su enlace", True),
    ("ENT", 4, "post", "/public/interview-invitations/{token}/reschedule-request", None, "ENT-1 · El candidato pide reprogramar con una nota (note obligatoria); avisa a quien agendó", True),
    ("ENT", 4, "get", "/public/offer-responses/{token}", None, "ENT-5 · Enlace seguro del candidato (sin sesión): la carta oferta final, su vencimiento y si aún puede responder", True),
    ("ENT", 4, "post", "/public/offer-responses/{token}/accept", None, "ENT-5 · RN-ENT-06 · El candidato acepta firmando con su nombre completo (signed_name, accept_terms = true); queda la evidencia (nombre, fecha, dirección, navegador y huella del texto). 409 offer_expired fuera de plazo", True),
    ("ENT", 4, "post", "/public/offer-responses/{token}/decline", None, "ENT-5 · El candidato rechaza la oferta con motivo (reason)", True),
    # DES-1 a DES-6 · Evaluación de desempeño: formularios y escalas versionados, población, red de evaluadores, ejecución, calibración y resultados.
    ("DES", 4, "post", "/rating-scales", "performance.review_templates.update", "DES-2 · Crear una escala (name, min_value, max_value, levels[{value, label, description}], description)", False),
    ("DES", 4, "patch", "/rating-scales/{id}", "performance.review_templates.update", "DES-2 · Editar una escala; si ya la usa un formulario publicado responde 409 scale_in_use (se crea otra)", False),
    ("DES", 4, "post", "/rating-scales/{id}/archive", "performance.review_templates.update", "DES-2 · Archivar una escala (ya no se elige para formularios nuevos)", False),
    ("DES", 4, "post", "/review-templates", "performance.review_templates.update", "DES-2 · Crear un formulario en borrador (name, description, rating_scale_id, sections[{title, kind: competencies|goals|questions|summary, weight, competencies_from_job_profile, questions[{text, kind: rating|text|choice, is_required, competency_id, applies_to[relaciones], help_text}]}])", False),
    ("DES", 4, "patch", "/review-templates/{id}", "performance.review_templates.update", "DES-2 · Editar un formulario en borrador (las secciones se reemplazan); publicado responde 409 template_not_editable", False),
    ("DES", 4, "post", "/review-templates/{id}/publish", "performance.review_templates.update", "DES-2 · Publicar el formulario: exige secciones con preguntas (o competencias del perfil), escala si califica y pesos que sumen 100; publicado ya no cambia", False),
    ("DES", 4, "post", "/review-templates/{id}/archive", "performance.review_templates.update", "DES-2 · Archivar el formulario (las campañas que lo usan siguen con él)", False),
    ("DES", 4, "post", "/review-templates/{id}/new-version", "performance.review_templates.update", "DES-2 · Versión nueva en borrador a partir de un formulario publicado o archivado (version + 1); 409 si ya hay un borrador", False),
    ("DES", 4, "post", "/review-cycles/{id}/clone", "performance.cycles.create", "DES-1 · Clonar una campaña anterior en borrador: formulario, pesos, filtros de población y formularios por nivel (sin evaluados); name y fechas pueden venir en el cuerpo", False),
    ("DES", 4, "get", "/review-cycles/{id}/participants", "performance.cycles.view", "DES-1 · Evaluados de la campaña dentro del alcance (?status, ?q), con su puesto, unidad y jefe congelados al lanzar y el avance de sus evaluaciones; los resultados solo con performance.reviews.results.view", False),
    ("DES", 4, "post", "/review-cycles/{id}/participants", "performance.cycles.update", "DES-1 · Agregar a una persona a mano (employment_id), en borrador o en evaluación (se congela y se le crean sus evaluaciones); 409 si ya está", False),
    ("DES", 4, "post", "/review-cycles/{id}/populate", "performance.cycles.update", "DES-1 · Armar la población con los filtros (population_filters: org_unit_ids con sus hijas, site_ids, job_profile_ids, job_level_ids; empresa y antigüedad mínima de la campaña); conserva a los agregados a mano y a los excluidos", False),
    ("DES", 4, "post", "/review-cycles/{id}/publish", "performance.reviews.share", "DES-6 · Publicar los resultados (en calibración → resultados publicados): exige la calibración cerrada; publica las evaluaciones, deja el informe PDF en el legajo y avisa al evaluado", False),
    ("DES", 4, "post", "/review-cycles/{id}/cancel", "performance.cycles.update", "DES-1 · Cancelar la campaña en borrador o en evaluación con motivo (reason); cancela las evaluaciones pendientes", False),
    ("DES", 4, "post", "/review-cycles/{id}/remind", "performance.cycles.update", "DES-4 · RN-DES-08 · Recordar ahora a los evaluadores con evaluaciones pendientes (un aviso por evaluador)", False),
    ("DES", 4, "get", "/review-cycles/{id}/progress", "performance.cycles.view", "DES-4 · Avance de la campaña por unidad y por tipo de evaluador (evaluaciones y enviadas), con la fecha límite y los días de gracia", False),
    ("DES", 4, "post", "/review-cycle-participants/{id}/exclude", "performance.cycles.update", "DES-1 · Excluir a un evaluado con motivo (reason); en evaluación se cancelan sus evaluaciones pendientes", False),
    ("DES", 4, "post", "/review-cycle-participants/{id}/include", "performance.cycles.update", "DES-1 · Volver a incluir a un evaluado excluido (solo en borrador)", False),
    ("DES", 4, "get", "/review-cycle-participants/{id}/reviewers", "performance.reviews.view", "DES-3 · Red de evaluadores del evaluado (RRHH, su jefe o él mismo): evaluadores por relación, propuestas por validar y avisos (sin jefe, tipos anónimos por debajo del mínimo); el evaluado no ve qué subordinados lo evalúan", False),
    ("DES", 4, "post", "/review-cycle-participants/{id}/reviewers", "performance.reviews.update", "DES-3 · Agregar un evaluador (employment_id, relationship, note): el evaluado propone pares (360°, quedan por validar), el jefe agrega pares u otros, RRHH cualquier relación; 409 si ya evalúa", False),
    ("DES", 4, "post", "/reviews/{id}/approve-nomination", "performance.reviews.update", "DES-3 · El jefe del evaluado (o RRHH) valida un evaluador propuesto: se le asigna la evaluación y se le avisa", False),
    ("DES", 4, "post", "/reviews/{id}/reject-nomination", "performance.reviews.update", "DES-3 · El jefe del evaluado (o RRHH) rechaza un evaluador propuesto con motivo (reason)", False),
    ("DES", 4, "get", "/me/reviews", "performance.reviews.view", "DES-4 · Mis evaluaciones por responder (y respondidas) y mis participaciones como evaluado, con si ya hay resultados publicados", False),
    ("DES", 4, "post", "/reviews/{id}/start", "performance.reviews.submit", "DES-4 · Empezar una evaluación asignada (el evaluador)", False),
    ("DES", 4, "post", "/reviews/{id}/submit", "performance.reviews.submit", "DES-4 · Enviar la evaluación (answers y overall_comment opcionales): exige las preguntas obligatorias y bloquea la edición (RN-DES-03)", False),
    ("DES", 4, "post", "/reviews/{id}/reopen", "performance.reviews.reopen", "DES-4 · RRHH reabre una evaluación enviada con motivo (reason) mientras la campaña sigue en evaluación", False),
    ("DES", 4, "post", "/reviews/{id}/cancel", "performance.cycles.update", "DES-4 · RRHH cancela una evaluación no enviada con motivo (reason)", False),
    ("DES", 4, "get", "/review-cycles/{id}/calibration-sessions", "performance.reviews.calibrate", "DES-5 · Sesiones de calibración de la campaña", False),
    ("DES", 4, "post", "/review-cycles/{id}/calibration-sessions", "performance.reviews.calibrate", "DES-5 · Abrir una sesión de calibración (name, org_unit_id opcional: la unidad con sus hijas) con la campaña en calibración", False),
    ("DES", 4, "get", "/review-cycles/{id}/distribution", "performance.reviews.results.view", "DES-5 · Distribución de resultados por nivel de la escala, por unidad o por jefe (?group_by=org_unit|manager), con el resultado calibrado si lo hay", False),
    ("DES", 4, "get", "/calibration-sessions/{id}", "performance.reviews.calibrate", "DES-5 · Sesión de calibración: evaluados de su alcance con resultado original y calibrado, distribución y ajustes registrados", False),
    ("DES", 4, "post", "/calibration-sessions/{id}/adjustments", "performance.reviews.calibrate", "DES-5 · RN-DES-05 · Ajustar un resultado (participant_id, new_score dentro de la escala, justification): guarda el original, el nuevo, quién y por qué", False),
    ("DES", 4, "post", "/calibration-sessions/{id}/close", "performance.reviews.calibrate", "DES-5 · Cerrar la sesión de calibración", False),
    ("DES", 4, "get", "/review-cycle-participants/{id}/results", "performance.reviews.view", "DES-6 · Resultado del evaluado por tipo de evaluador y por competencia, con comentarios agregados según anonimato (RN-DES-02): el propio solo publicado (409 results_not_published); el ajeno con performance.reviews.results.view, que queda en el registro de accesos", False),
    ("DES", 4, "post", "/review-cycle-participants/{id}/feedback-meeting", "performance.reviews.share", "DES-6 · El jefe (o RRHH) registra la reunión de devolución (held_at, notes) con los resultados publicados", False),
    ("DES", 4, "post", "/review-cycle-participants/{id}/acknowledge", "performance.reviews.update", "DES-6 · El evaluado da acuse de sus resultados publicados (comment opcional)", False),
    ("DES", 4, "get", "/employments/{employment_id}/performance-results", "performance.reviews.view", "DES-6 · Pestaña de desempeño de la ficha: resultados publicados de la relación laboral (la propia o con performance.reviews.results.view; queda en el registro de accesos)", False),
    # OFF-2 · OFF-3 · OFF-4 · Tareas de salida, entrevista confidencial, analítica de motivos y acceso del ex colaborador.
    ("OFF", 4, "post", "/offboarding-processes/{id}/tasks/{task_id}/complete", "onboarding.offboardings.complete_task", "OFF-2 · Completar una tarea de salida (su responsable, por usuario o por rol, o RRHH con onboarding.offboardings.update; notes opcional). La devolución de activos no se completa con activos sin devolver (422 assets_pending, RN-OFF-04); la liquidación, los documentos de cese y la desactivación de accesos se completan solos (409). Al quedar las obligatorias completas el proceso pasa a «pendiente de liquidación» si la liquidación no está pagada", False),
    ("OFF", 4, "post", "/offboarding-processes/{id}/tasks/{task_id}/skip", "onboarding.offboardings.update", "OFF-2 · Omitir una tarea opcional con motivo (reason); una obligatoria no se omite (409)", False),
    ("OFF", 4, "get", "/offboarding-processes/{id}/exit-interview", "onboarding.offboardings.exit_reason.view", "OFF-3 · Entrevista de salida confidencial: entrevistador, fechas, motivo principal, si recomendaría la empresa, respuestas de la guía y notas (descifradas; la lectura queda en data_access_logs, RN-OFF-05)", False),
    ("OFF", 4, "put", "/offboarding-processes/{id}/exit-interview", "onboarding.offboardings.exit_reason.view", "OFF-3 · Registrar o corregir la entrevista de salida (interviewer_user_id, scheduled_at, conducted_at, main_reason_code, would_recommend 0-10, answers[{question, answer}], notes); exige también onboarding.offboardings.update. Con conducted_at completa la tarea de entrevista. Un proceso cerrado o cancelado no se edita (409)", False),
    ("OFF", 4, "get", "/offboarding-turnover-reasons", "onboarding.offboardings.view", "OFF-3 · Motivos de salida para la analítica de rotación (?from, ?to, ?legal_entity_id): ceses por tipo y por motivo del catálogo, voluntarios e involuntarios; con onboarding.offboardings.exit_reason.view también el motivo principal declarado en la entrevista. Solo cantidades", False),
    ("OFF", 4, "get", "/me/offboarding-tasks", "onboarding.offboardings.complete_task", "OFF-2 · Tareas de salida abiertas asignadas a quien consulta (por usuario o por su rol), con el proceso y la persona que sale", False),
    ("OFF", 4, "get", "/me/former-employee-documents", None, "OFF-4 · Portal del ex colaborador: sus boletas publicadas y sus documentos de cese mientras dure el acceso (offboarding.acceso_ex_colaborador_dias); access_until indica hasta cuándo", False),
    ("OFF", 4, "get", "/me/former-employee-documents/{id}/file", None, "OFF-4 · Descargar una boleta o documento de cese propio dentro del plazo de acceso", False),
    # ESS-4 · Constancias desde el portal: catálogo, solicitud propia, emisión automática (constancias.emision_automatica), flujo de aprobación o emisión por RRHH; el PDF queda en el legajo.
    ("ESS", 1, "get", "/certificate-types", "people.certificates.request", "Constancias que el colaborador puede pedir para su relación laboral (?employment_id propia): trabajo, vacaciones y remuneraciones (esta solo con people.employments.salary.view propio); indica si se emite al instante", False),
    ("ESS", 1, "get", "/certificate-requests", "people.certificates.view", "Solicitudes de constancias: las propias para el colaborador, las del alcance para RRHH; ?filter[status], ?filter[employment_id], ?q", False),
    ("ESS", 1, "post", "/certificate-requests", "people.certificates.request", "Pedir una constancia propia (employment_id, kind, purpose). Si su tipo es de emisión automática se emite al instante (201 issued); si hay flujo publicado para certificate_request entra a aprobación; si no, espera a RRHH. 422 kind_not_available si el tipo no está disponible", False),
    ("ESS", 1, "get", "/certificate-requests/{id}", "people.certificates.view", "Detalle de una solicitud de constancia con su aprobación y el documento emitido", False),
    ("ESS", 1, "post", "/certificate-requests/{id}/issue", "people.certificates.issue", "RRHH emite la constancia pedida: genera el PDF y lo guarda en el legajo del colaborador (visible para él). 409 invalid_transition si ya se emitió o se rechazó", False),
    ("ESS", 1, "post", "/certificate-requests/{id}/reject", "people.certificates.issue", "RRHH rechaza la solicitud con motivo (reason). 409 invalid_transition si ya se emitió o se rechazó", False),
    ("ESS", 1, "get", "/certificate-requests/{id}/file", "people.certificates.view", "Descargar el PDF de una constancia emitida (cada descarga queda en el registro de accesos)", False),
    # ESS-5 · Tipos de solicitud a RRHH configurables, mensajes con adjunto e historial.
    ("ESS", 1, "get", "/ticket-categories", "helpdesk.tickets.create", "Tipos de solicitud a RRHH activos (los archivados con ?include_archived=true y helpdesk.settings.update): nombre, descripción, rol que la atiende, si exige adjunto y si es confidencial", False),
    ("ESS", 1, "post", "/ticket-categories", "helpdesk.settings.update", "Crear un tipo de solicitud a RRHH (code, name, description, default_assignee_role_id, requires_attachment, is_confidential, sort_order)", False),
    ("ESS", 1, "patch", "/ticket-categories/{id}", "helpdesk.settings.update", "Editar un tipo de solicitud a RRHH; status active|archived para archivarlo o reactivarlo (las solicitudes existentes lo conservan)", False),
    ("ESS", 1, "post", "/tickets/{id}/messages", "helpdesk.tickets.create", "Agregar un mensaje con adjunto opcional (multipart: body, file, is_internal_note). Si la solicitud espera información y responde el solicitante, vuelve a «en atención» (ME-31 responder). La nota interna solo la ve RRHH (helpdesk.tickets.update)", False),
    ("ESS", 1, "get", "/tickets/{id}/messages/{message_id}/file", "helpdesk.tickets.view", "Descargar el adjunto de un mensaje (se registra la descarga)", False),
    # HSD-1 a HSD-7 · Mesa de ayuda de RRHH (módulo helpdesk): colas, SLA, respuestas, base de conocimiento, valoración y reportes.
    ("HSD", 6, "get", "/ticket-queues", "helpdesk.tickets.update", "Colas de la mesa de ayuda con sus agentes, modo de asignación (manual o turno rotativo), supervisor, confidencialidad y solicitudes abiertas (HSD-4); 403 module_not_enabled sin el módulo", False),
    ("HSD", 6, "post", "/ticket-queues", "helpdesk.settings.update", "Crear una cola (name, description, assignment_mode manual|round_robin, supervisor_user_id, is_confidential, member_user_ids); 409 si el nombre ya existe", False),
    ("HSD", 6, "patch", "/ticket-queues/{id}", "helpdesk.settings.update", "Editar una cola o sus agentes; status archived la archiva (las solicitudes conservan su cola); queda auditado", False),
    ("HSD", 6, "post", "/tickets/{id}/move", "helpdesk.tickets.assign", "Mover la solicitud abierta a otra cola con motivo (queda en el historial); libera al asignado si no es agente de la nueva cola y, con turno rotativo, reasigna (HSD-4)", False),
    ("HSD", 6, "get", "/ticket-response-templates", "helpdesk.tickets.update", "Respuestas predefinidas activas: las generales y las de las colas del agente (todas para quien configura) (HSD-4)", False),
    ("HSD", 6, "post", "/ticket-response-templates", "helpdesk.settings.update", "Crear una respuesta predefinida (name, body, ticket_queue_id opcional, kb_article_id opcional)", False),
    ("HSD", 6, "patch", "/ticket-response-templates/{id}", "helpdesk.settings.update", "Editar o archivar (status archived) una respuesta predefinida", False),
    ("HSD", 6, "get", "/helpdesk/workload", "helpdesk.tickets.assign", "Carga por agente: solicitudes abiertas asignadas por estado y vencidas, de todas las colas (alcance organización) o de las colas del usuario (HSD-4)", False),
    ("HSD", 6, "get", "/sla-policies", "helpdesk.settings.update", "Políticas de SLA con plazos de primera respuesta y de resolución por prioridad, horario hábil o corrido y porcentaje de aviso (HSD-3)", False),
    ("HSD", 6, "post", "/sla-policies", "helpdesk.settings.update", "Crear una política de SLA (name, first_response_hours, resolution_hours, business_hours_only, warn_before_pct, targets[{priority, first_response_hours, resolution_hours}]); 422 si la resolución es menor que la primera respuesta", False),
    ("HSD", 6, "patch", "/sla-policies/{id}", "helpdesk.settings.update", "Editar o archivar una política de SLA; las solicitudes ya creadas conservan sus plazos", False),
    ("HSD", 6, "get", "/helpdesk/knowledge", "helpdesk.tickets.create", "Buscador de la base de conocimiento: artículos y preguntas frecuentes de la organización visibles para el usuario (o, con for_ticket_id, para el solicitante de esa solicitud) (HSD-6)", False),
    ("HSD", 6, "get", "/helpdesk/suggestions", "helpdesk.tickets.create", "Artículos sugeridos para el asunto que escribe el solicitante, solo los que puede ver (HSD-6)", False),
    ("HSD", 6, "post", "/tickets/{id}/articles", "helpdesk.tickets.update", "Enlazar artículos usados para resolver la solicitud (deben ser visibles para el solicitante); 403 sobre la propia solicitud (RN-HSD-07)", False),
    ("HSD", 6, "post", "/tickets/{id}/rate", "helpdesk.tickets.create", "Valoración del solicitante (rating 1 a 5 y comentario) de su solicitud resuelta o cerrada, una sola vez (HSD-7); 409 si no corresponde", False),
    ("HSD", 6, "get", "/helpdesk/report", "helpdesk.tickets.view", "Reporte de la mesa de ayuda: volumen por estado, tiempos promedio, cumplimiento de SLA por tipo y por cola, satisfacción, artículos más usados y tipos sin artículo; sin lo confidencial (RN-HSD-05). Requiere alcance de organización (HSD-7)", False),
    ("HSD", 6, "get", "/kb-categories", "help.org_articles.view", "Categorías de la base de conocimiento de la organización (las mismas del centro de ayuda) con su cantidad de artículos (HSD-5)", False),
    ("HSD", 6, "post", "/kb-categories", "help.org_articles.update", "Crear una categoría de la base de conocimiento (name, description, parent_id, sort_order); 409 si el nombre ya existe", False),
    ("HSD", 6, "patch", "/kb-categories/{id}", "help.org_articles.update", "Editar o archivar (status archived) una categoría de la base de conocimiento", False),
    # DOC-1 · DOC-2 · Legajo digital: carpetas y tipos, alta y versiones por multipart, descarga y vista previa, vencimientos y papelera.
    ("DOC", 1, "get", "/document-categories", "documents.documents.view", "Carpetas del legajo (personal, contratos, boletas, certificados, vacaciones, SST, evaluaciones, capacitaciones) con sus tipos documentales: confidencialidad, visibilidad para el colaborador, revisión, vencimiento y anticipación del aviso (RN-DOC-09)", False),
    ("DOC", 1, "post", "/document-categories", "documents.document_types.update", "Crear un tipo documental dentro de una carpeta (o una carpeta propia de la organización)", False),
    ("DOC", 1, "patch", "/document-categories/{id}", "documents.document_types.update", "Editar nombre, confidencialidad, visibilidad, revisión y vencimiento de un tipo o carpeta; los documentos ya subidos conservan su clasificación", False),
    ("DOC", 1, "post", "/document-categories/{id}/archive", "documents.document_types.update", "Archivar un tipo documental: deja de ofrecerse al subir; sus documentos siguen en el legajo", False),
    ("DOC", 1, "post", "/document-categories/{id}/restore", "documents.document_types.update", "Restaurar un tipo documental archivado", False),
    ("DOC", 1, "post", "/documents", "documents.documents.create", "Subir un documento al legajo (multipart: file, category_id, title, employment_id o legal_entity_id, issued_on, expires_on, classification, visible_to_employee, description). Nace vigente; si lo sube el propio colaborador y su tipo exige revisión, queda en revisión", False),
    ("DOC", 1, "post", "/documents/{id}/approve", "documents.documents.approve", "Aprobar un documento en revisión (ME-12): queda vigente y, si su tipo vence, se agenda el aviso", False),
    ("DOC", 1, "post", "/documents/{id}/reject", "documents.documents.approve", "Rechazar un documento en revisión con motivo; se avisa al titular", False),
    ("DOC", 1, "delete", "/documents/{id}", "documents.documents.update", "Mover a la papelera un documento subido por error (no los que generan o firman otros módulos); se restaura desde la papelera y solo se depura al vencer la conservación legal", False),
    ("DOC", 1, "get", "/documents/expiring", "documents.documents.view", "Documentos por vencer y vencidos con su titular y su responsable (DOC-2 · RN-DOC-09), dentro del alcance del usuario", False),
    ("DOC", 1, "get", "/documents/{id}/versions", "documents.documents.view", "Versiones del documento, de la más reciente a la primera, con su huella, fechas y autor (RN-DOC-01)", False),
    ("DOC", 1, "post", "/documents/{id}/versions", "documents.documents.new_version", "Subir una versión nueva (multipart: file, issued_on, expires_on, notes); la anterior se conserva. No se admite en documentos firmados ni en los que gestiona otro módulo (RN-DOC-02)", False),
    ("DOC", 1, "get", "/documents/{id}/file", "documents.documents.view", "Descargar o previsualizar (inline=true) la versión vigente; si el documento es confidencial la lectura queda en el registro de accesos (RN-DOC-08)", False),
    ("DOC", 1, "get", "/documents/{id}/versions/{version}/file", "documents.documents.view", "Descargar o previsualizar una versión anterior", False),
    ("DOC", 1, "get", "/employments/{employment_id}/documents", "documents.documents.view", "Legajo de la relación laboral por carpeta: documentos propios y los que aportan otros módulos (contratos, sustentos y certificados de ausencias) sin duplicar archivos; cada uno según los permisos de quien consulta", False),
    ("DOC", 1, "get", "/employments/{employment_id}/linked-documents/{ref}/file", "documents.documents.view", "Descargar o previsualizar un documento que aporta otro módulo al legajo (exige además el permiso de ese módulo)", False),
    # DOC-3 · Solicitud de documentos: RRHH pide, el colaborador entrega desde el portal y la revisión va por el motor de aprobaciones.
    ("DOC", 1, "post", "/document-requests", "documents.documents.request", "Solicitar un tipo documental a una o varias personas (category_id, employment_ids o filter {legal_entity_id, org_unit_id, site_id}, title, instructions, due_on): crea una solicitud por persona en el mismo envío y avisa a cada colaborador", False),
    ("DOC", 1, "post", "/document-requests/{id}/submit", "documents.documents.create", "Entregar el documento solicitado (multipart: file, issued_on, expires_on): entra al legajo en revisión y la aprobación sigue el flujo publicado (document_request); una solicitud rechazada se vuelve a entregar", False),
    ("DOC", 1, "post", "/document-requests/{id}/cancel", "documents.documents.request", "Cancelar una solicitud pendiente, entregada o rechazada (reason); anula la aprobación en curso", False),
    # DOC-4 · DOC-5 · Plantillas: catálogo de variables, vista previa con datos reales y generación de PDF al legajo.
    ("DOC", 1, "get", "/document-templates/variables", "documents.templates.view", "Catálogo de variables seguras de la ficha, la empresa, el contrato y la compensación ({{grupo.variable}}), con su descripción, ejemplo y el permiso de campo que exigen (RN-DOC-10); también la sintaxis de bloques condicionales {{#if variable}}…{{else}}…{{/if}}", False),
    ("DOC", 1, "post", "/document-templates/{id}/preview", "documents.templates.generate", "Vista previa con los datos vigentes de una relación laboral (employment_id; body opcional para probar el borrador sin guardarlo): texto resuelto, variables desconocidas y las omitidas por falta de permiso de campo. La lectura de un dato sensible queda en el registro de accesos", False),
    ("DOC", 1, "post", "/document-templates/{id}/generate", "documents.templates.generate", "Generar el PDF desde la versión publicada para una o varias relaciones laborales (employment_ids): una sola se genera en el acto y varias en segundo plano; devuelve el lote con su avance y el documento de cada persona en el legajo (versión nueva si ya se generó antes). 403 si la plantilla usa una variable cuyo permiso de campo no se tiene (RN-DOC-10)", False),
    # CON-2 · CON-3 · Contrato (ME-11): acciones, documento, firma registrada, renovación y adendas.
    ("CON", 1, "post", "/contracts/{id}/submit", "contracts.contracts.create", "Enviar el borrador: valida tipo, fechas, causa objetiva, periodo de prueba y topes (RN-CON-01/02/03/07); queda en aprobación o, si la organización no la exige, en firma con su documento", False),
    ("CON", 1, "post", "/contracts/{id}/approve", "contracts.contracts.approve", "Aprobar el contrato: genera el documento desde la plantilla y lo deja listo para firmar", False),
    ("CON", 1, "post", "/contracts/{id}/return", "contracts.contracts.approve", "Devolver el contrato a borrador con observaciones (reason)", False),
    ("CON", 1, "post", "/contracts/{id}/register-signature", "contracts.contracts.issue", "Registrar el ejemplar firmado por ambas partes (multipart: file, signed_on, origin); desde borrador solo el contrato físico escaneado (RN-CON-06). Si la fecha de inicio llegó, rige", False),
    ("CON", 1, "post", "/contracts/{id}/decline-signature", "contracts.contracts.issue", "La firma no se completó: el contrato vuelve a borrador (reason)", False),
    ("CON", 1, "post", "/contracts/{id}/void", "contracts.contracts.update", "Anular el contrato antes de que empiece a regir (reason)", False),
    ("CON", 1, "post", "/contracts/{id}/terminate", "contracts.contracts.terminate", "Terminar el contrato vigente o vencido (reason, effective_on)", False),
    ("CON", 1, "post", "/contracts/{id}/renew", "contracts.contracts.renew", "Renovar o convertir: crea el contrato sucesor en borrador enlazado al anterior; superar los topes acumulados responde 422 contract_limit_exceeded con la explicación, salvo confirmación expresa (confirm_over_limit=true) con motivo (over_limit_reason), que queda auditada (CON-4)", False),
    # CON-4 · Por vencer y vencidos sin regularizar, con el acumulado frente al tope y la acción sugerida.
    ("CON", 1, "get", "/contracts/expiring", "contracts.contracts.view", "Contratos que vencen dentro de la ventana (por defecto, la mayor anticipación de aviso de su empresa) y vencidos sin regularizar (RN-CON-05), con días para vencer, acumulado frente al tope (RN-CON-02/03) y acción sugerida (renew, convert_indefinite, continue_renewal, regularize); excluye los regularizados", False),
    ("CON", 1, "get", "/contracts/{id}/document", "contracts.contracts.view", "Descargar el documento vigente del contrato (generado o firmado)", False),
    ("CON", 1, "get", "/employments/{employment_id}/contracts", "contracts.contracts.view", "Cadena de contratos de la relación en orden: contrato inicial, renovaciones y sus adendas (CON-3)", False),
    ("CON", 1, "post", "/contract-addenda/{id}/issue", "contracts.addenda.issue", "Emitir la adenda: genera su documento y la deja en firma", False),
    ("CON", 1, "post", "/contract-addenda/{id}/register-signature", "contracts.addenda.issue", "Registrar la adenda firmada (multipart: file, signed_on, origin); aplica sus cambios con vigencia (RN-CON-08)", False),
    ("CON", 1, "post", "/contract-addenda/{id}/cancel", "contracts.addenda.cancel", "Cancelar la adenda antes de firmarse (reason)", False),
    ("CON", 1, "get", "/contract-addenda/{id}/document", "contracts.addenda.view", "Descargar el documento vigente de la adenda", False),
    # DOC-6 · DOC-7 · DOC-8 · Flujo de firma: evidencia, documento y constancia; el firmante firma desde el portal.
    ("DOC", 1, "get", "/signature-requests/{id}/evidence", "documents.signature_requests.evidence", "Evidencia de la firma (DOC-7): eventos encadenados (huella SHA-256 del documento, IP, dispositivo, canal del código, evidencia del proveedor con certificado y sello de tiempo), si la cadena está íntegra (chain_valid) y si el archivo firmado no cambió (document_intact)", False),
    ("DOC", 1, "get", "/signature-requests/{id}/document", "documents.signature_requests.view", "Versión del documento que se envió a firma", False),
    ("DOC", 1, "get", "/signature-requests/{id}/certificate", "documents.signature_requests.view", "Constancia de firma (PDF) con la huella del documento y la evidencia de cada firmante; existe al completarse", False),
    ("DOC", 1, "get", "/me/signature-requests", "documents.signature_requests.sign", "Mis documentos por firmar y firmados (portal): los abiertos primero, con my_turn y my_status", False),
    ("DOC", 1, "get", "/me/signature-requests/{id}", "documents.signature_requests.sign", "Una solicitud de firma donde soy firmante", False),
    ("DOC", 1, "get", "/me/signature-requests/{id}/document", "documents.signature_requests.sign", "El documento que debo firmar (o la constancia, si ya se completó)", False),
    ("DOC", 1, "post", "/me/signature-requests/{id}/view", "documents.signature_requests.sign", "Registrar que abrí el documento (fecha, hora, IP y dispositivo)", False),
    ("DOC", 1, "post", "/me/signature-requests/{id}/code", "documents.signature_requests.sign", "Enviarme el código de un solo uso para firmar (correo o SMS); 409 not_your_turn si aún no me toca", False),
    ("DOC", 1, "post", "/me/signature-requests/{id}/sign", "documents.signature_requests.sign", "Firmar con el código (code); 422 si el código no es válido, 409 document_changed si el documento cambió después del envío", False),
    ("DOC", 1, "post", "/me/signature-requests/{id}/decline", "documents.signature_requests.decline", "Rechazar la firma con motivo (reason); la solicitud termina y se avisa a quien la envió", False),
    # CON-5 · Renovación masiva con firma.
    ("CON", 1, "get", "/contract-renewal-batches", "contracts.contracts.view", "Lotes de renovación masiva con su avance", False),
    ("CON", 1, "post", "/contract-renewal-batches", "contracts.contracts.bulk_renew", "Crear un lote de renovación (name, new_end_date, contract_ids): cada contrato se revisa contra el tope acumulado (RN-CON-02/03) y el que lo supera queda excluido con la explicación", False),
    ("CON", 1, "get", "/contract-renewal-batches/{id}", "contracts.contracts.view", "Lote con cada contrato: decisión, control del tope, contrato sucesor y avance de firma", False),
    ("CON", 1, "post", "/contract-renewal-batches/{id}/send", "contracts.contracts.bulk_renew", "Generar las renovaciones (contrato sucesor y documento desde plantilla) y enviarlas a firma en lote; lo que falla queda informado en su fila", False),
    ("CON", 1, "post", "/contract-renewal-batches/{id}/cancel", "contracts.contracts.bulk_renew", "Cancelar un lote en borrador", False),
    ("CON", 1, "post", "/remote-work-agreements/{id}/approve", "contracts.remote_work.decide", "Aprobar la solicitud de teletrabajo (responded_on = hoy)", False),
    ("CON", 1, "post", "/remote-work-agreements/{id}/reject", "contracts.remote_work.decide", "Rechazar la solicitud de teletrabajo con su motivo (reason)", False),
    ("CON", 1, "post", "/remote-work-agreements/{id}/issue", "contracts.remote_work.issue", "Emitir el acuerdo: exige el contenido mínimo completo (RN-CON-10, 422 con missing_content), genera su documento y lo deja en firma", False),
    ("CON", 1, "post", "/remote-work-agreements/{id}/register-signature", "contracts.remote_work.issue", "Registrar el acuerdo firmado (multipart: file, signed_on, origin); queda vigente", False),
    ("CON", 1, "post", "/remote-work-agreements/{id}/end", "contracts.remote_work.issue", "Terminar el acuerdo vigente (ends_on, reason)", False),
    ("CON", 1, "get", "/remote-work-agreements/{id}/document", "contracts.remote_work.view", "Descargar el documento vigente del acuerdo de teletrabajo", False),
    ("COL", 1, "get", "/people/document-match", "people.people.view", "Buscar una persona por su documento (RN-COL-01): si ya existe, devuelve su identificación y sus relaciones para ofrecer reingreso o relación adicional", False),
    ("COL", 1, "get", "/employment-options", "people.employments.view", "Opciones del formulario de ingreso: empresas, puestos, posiciones libres, unidades, sedes, centros de costo, tipos de contrato, regímenes y jefes", False),
    ("COL", 1, "post", "/employments/{id}/cancel", "people.employments.update", "Anular un ingreso que aún no empezó (ME-01: Por ingresar → Anulada); libera la posición", False),
    ("HIS", 1, "get", "/compensation-concepts", "people.compensations.view", "Conceptos fijos recurrentes del paquete de país que se pueden asignar como componentes de la compensación (HIS-3)", False),
    ("COL", 1, "get", "/termination-reasons", "people.employments.terminate", "Motivos de cese de la organización, enlazados a la Tabla 17 del paquete de país (COL-11)", False),
    # COL-3 · COL-5 · Ficha 360: cabecera y datos laborales vigentes (la asignación cambia con un movimiento).
    ("COL", 1, "get", "/employments/{id}/profile", "people.employments.view", "Cabecera de la ficha 360: nombre, foto, puesto, unidad, estado, antigüedad calculada por el servidor y las otras relaciones laborales de la persona (dentro del alcance) para cambiar de ficha", False),
    # HIS-5 · Línea de tiempo laboral.
    ("HIS", 1, "get", "/employments/{id}/timeline", "people.employments.view", "Línea de tiempo laboral de la relación: ingreso o reingreso, movimientos con el antes y el después de cada campo, cambios de sueldo (solo con people.employments.salary.view; lectura registrada), contratos y adendas, estados y cese; cada tipo exige además el permiso de su recurso (meta.types)", False),
    ("COL", 1, "get", "/employments/{id}/work-data", "people.employments.view", "Datos laborales vigentes a una fecha (código, empresa, sede, unidad, puesto, posición, jefe, centro de costo, modalidad, régimen, contrato, estado): cada uno con su valor, desde cuándo rige y la historia a la que enlaza; antigüedad calculada", False),
    # COL-4 · Datos personales de la persona (compartidos entre sus relaciones laborales).
    ("COL", 1, "get", "/people/{id}/photo", "people.people.view", "Foto de la persona (404 si no tiene)", False),
    ("COL", 1, "post", "/people/{id}/photo", "people.people.update", "Subir o reemplazar la foto (PNG, JPEG o WebP hasta 1 MB)", False),
    ("COL", 1, "delete", "/people/{id}/photo", "people.people.update", "Quitar la foto", False),
    ("COL", 1, "get", "/people/{id}/addresses", "people.people.view", "Direcciones vigentes de la persona (con history=true también las anteriores); exige people.people.personal_data.view y cada lectura queda registrada", False),
    ("COL", 1, "post", "/people/{id}/addresses", "people.people.update", "Registrar una dirección: la anterior del mismo tipo queda como histórica (exige people.people.personal_data.edit)", False),
    ("COL", 1, "patch", "/people/{id}/addresses/{address_id}", "people.people.update", "Corregir una dirección (exige people.people.personal_data.edit; queda auditado)", False),
    ("COL", 1, "delete", "/people/{id}/addresses/{address_id}", "people.people.update", "Eliminar una dirección (pasa a la papelera; exige people.people.personal_data.edit)", False),
    ("COL", 1, "get", "/people/{id}/emergency-contacts", "people.people.view", "Contactos de emergencia de la persona; exige people.people.personal_data.view y cada lectura queda registrada", False),
    ("COL", 1, "post", "/people/{id}/emergency-contacts", "people.people.update", "Agregar un contacto de emergencia (exige people.people.personal_data.edit)", False),
    ("COL", 1, "patch", "/people/{id}/emergency-contacts/{contact_id}", "people.people.update", "Editar un contacto de emergencia (exige people.people.personal_data.edit)", False),
    ("COL", 1, "delete", "/people/{id}/emergency-contacts/{contact_id}", "people.people.update", "Eliminar un contacto de emergencia (exige people.people.personal_data.edit)", False),
    ("COL", 1, "get", "/people/{id}/sensitive-data", "people.people.view", "Condición de discapacidad y grupo sanguíneo con su consentimiento (exige people.people.health_data.view; cada lectura queda registrada)", False),
    ("COL", 1, "put", "/people/{id}/sensitive-data", "people.people.update", "Registrar la condición de discapacidad o el grupo sanguíneo; la discapacidad exige consentimiento expreso (RN-COL-08) y los permisos health_data.view y personal_data.edit", False),
    # COL-6 · Derechohabientes: baja con fecha y motivo (no se borran) y documento de sustento.
    ("COL", 1, "post", "/employments/{employment_id}/dependents/{id}/deregister", "people.dependents.update", "Dar de baja a un derechohabiente con fecha y motivo (registro laboral y seguros); queda en la historia", False),
    ("COL", 1, "get", "/employments/{employment_id}/dependents/{id}/proof", "people.dependents.view", "Descargar el documento de sustento del derechohabiente (se registra la descarga)", False),
    ("COL", 1, "post", "/employments/{employment_id}/dependents/{id}/proof", "people.dependents.update", "Subir o reemplazar el documento de sustento (multipart, campo file; PDF, JPG o PNG). Con sustento, un hijo cuenta para la asignación familiar (RN-COL-07)", False),
    # COL-7 · Régimen pensionario, salud y seguros del trabajador (con vigencia).
    ("COL", 1, "get", "/employments/{employment_id}/pension-affiliations", "people.employments.view", "Historia de la afiliación previsional (sistema, administradora, tipo de comisión) con vigencia; el código de afiliado solo con permiso de datos personales", False),
    ("COL", 1, "post", "/employments/{employment_id}/pension-affiliations", "people.employments.update", "Registrar un cambio de AFP, de tipo de comisión o de sistema desde una fecha efectiva: cierra la afiliación vigente el día anterior", False),
    ("COL", 1, "get", "/employments/{employment_id}/health-regimes", "people.employments.view", "Historia del régimen de salud (EsSalud, EPS con plan, SIS) con vigencia", False),
    ("COL", 1, "post", "/employments/{employment_id}/health-regimes", "people.employments.update", "Registrar un cambio del régimen de salud desde una fecha efectiva (EPS exige entidad y plan)", False),
    ("COL", 1, "get", "/employments/{employment_id}/insurance-coverages", "people.employments.view", "Coberturas del trabajador en las pólizas del empleador (Vida Ley, SCTR salud y pensión, plan de salud)", False),
    ("COL", 1, "post", "/employments/{employment_id}/insurance-coverages", "people.employments.update", "Incluir al trabajador en una póliza de su empresa desde una fecha", False),
    ("COL", 1, "post", "/employments/{employment_id}/insurance-coverages/{id}/end", "people.employments.update", "Terminar la cobertura del trabajador en una póliza (fecha de fin)", False),
    ("COL", 1, "get", "/employments/{employment_id}/life-insurance-declarations", "people.employments.view", "Declaraciones de beneficiarios de Vida Ley, la vigente primero; los beneficiarios solo con permiso de datos personales", False),
    ("COL", 1, "post", "/employments/{employment_id}/life-insurance-declarations", "people.employments.update", "Archivar una declaración firmada de beneficiarios de Vida Ley (multipart: beneficiaries en JSON que suman 100 %, signed_on y file); la anterior queda reemplazada", False),
    ("COL", 1, "get", "/employments/{employment_id}/life-insurance-declarations/{id}/file", "people.employments.view", "Descargar la declaración firmada (exige además permiso de datos personales; se registra la descarga)", False),
    ("COL", 1, "get", "/pension-funds", "people.employments.view", "Administradoras y sistemas de pensiones del país (?country=PE)", False),
    ("COL", 1, "get", "/health-providers", "people.employments.view", "Entidades de salud y aseguradoras con las que trabaja la organización", False),
    ("COL", 1, "post", "/health-providers", "org.legal_entities.update", "Registrar una EPS o aseguradora de la organización", False),
    ("COL", 1, "get", "/insurance-policies", "org.legal_entities.view", "Pólizas del empleador por empresa (Vida Ley, SCTR, plan de salud), con el alcance de empresa del usuario", False),
    ("COL", 1, "post", "/insurance-policies", "org.legal_entities.update", "Registrar una póliza del empleador para una empresa", False),
    ("COL", 1, "patch", "/insurance-policies/{id}", "org.legal_entities.update", "Actualizar una póliza (aseguradora, número, fin, estado)", False),
    # COL-8 · Cuentas de pago con vigencia y aprobación de cuatro ojos (RN-COL-11).
    ("COL", 1, "get", "/employments/{employment_id}/bank-accounts", "people.employments.view", "Cuentas de pago (haberes, CTS) con vigencia y estado; el número y el CCI completos solo con people.people.bank_account.view", False),
    ("COL", 1, "post", "/employments/{employment_id}/bank-accounts", "people.people.bank_account.edit", "Registrar una cuenta nueva o el cambio de la vigente: queda pendiente de aprobación y se avisa al titular por un canal distinto", False),
    ("COL", 1, "post", "/employments/{employment_id}/bank-accounts/{id}/approve", "people.change_requests.approve", "Aprobar el cambio de cuenta (otra persona que quien lo registró): cierra la cuenta anterior y rige desde su fecha", False),
    ("COL", 1, "post", "/employments/{employment_id}/bank-accounts/{id}/reject", "people.change_requests.approve", "Rechazar el cambio de cuenta con motivo", False),
    ("COL", 1, "post", "/employments/{employment_id}/bank-accounts/{id}/cancel", "people.people.bank_account.edit", "Cancelar un cambio de cuenta pendiente con motivo", False),
    ("SEG", 0, "post", "/auth/login", None, "Iniciar sesión (correo o documento de identidad + clave)", True),
    ("SEG", 0, "post", "/auth/password/forgot", None, "Solicitar el enlace de recuperación de clave (misma respuesta exista o no el correo)", True),
    ("SEG", 0, "post", "/auth/password/reset", None, "Restablecer la clave con el enlace de un solo uso", True),
    ("SEG", 0, "post", "/auth/invitation/accept", None, "Activar la cuenta con el enlace de invitación y definir la clave", True),
    ("SEG", 0, "post", "/auth/otp/request", None, "Pedir un código de ingreso por SMS/WhatsApp con el documento (responde igual exista o no)", True),
    ("SEG", 0, "post", "/auth/otp/verify", None, "Ingresar con documento y código de un solo uso (caduca, un uso, tope de intentos)", True),
    ("SEG", 0, "post", "/auth/activation/code", None, "Activar la cuenta sin correo: documento, código de activación y clave nueva", True),
    ("SEG", 0, "get", "/me/sessions", "-", "Sesiones abiertas del usuario actual (dispositivo, IP, último uso) y márgenes de sesión", False),
    ("SEG", 0, "post", "/me/sessions/{id}/revoke", "-", "Cerrar una de las propias sesiones", False),
    ("SEG", 0, "post", "/me/password", "-", "Cambiar la propia clave (exige la actual, aplica la política y cierra las demás sesiones)", False),
    ("SEG", 0, "post", "/users/{id}/revoke-sessions", "identity.users.suspend", "Forzar el cierre de todas las sesiones de un usuario (con motivo, auditado)", False),
    ("SEG", 0, "post", "/auth/mfa/verify", "-", "Segundo paso del ingreso: código de la aplicación autenticadora o código de respaldo", False),
    ("SEG", 0, "get", "/me/mfa", "-", "Estado del segundo factor del usuario actual (activo, exigido, códigos de respaldo restantes, paso pendiente)", False),
    ("SEG", 0, "post", "/me/mfa/totp", "-", "Iniciar la configuración de la aplicación autenticadora (secreto y URI otpauth)", False),
    ("SEG", 0, "post", "/me/mfa/totp/confirm", "-", "Confirmar la aplicación autenticadora con un código; devuelve los códigos de respaldo una sola vez", False),
    ("SEG", 0, "post", "/me/mfa/recovery-codes", "-", "Generar códigos de respaldo nuevos (exige la clave; invalida los anteriores)", False),
    ("SEG", 0, "post", "/me/mfa/disable", "-", "Desactivar el segundo factor (exige la clave, auditado; no procede si un rol lo exige)", False),
    ("SEG", 0, "post", "/users/{id}/activation-code", "identity.users.invite", "Emitir el código de activación de un usuario sin correo (se muestra una vez o se envía por SMS/WhatsApp)", False),
    ("SEG", 0, "post", "/roles/{id}/mfa-requirement", "identity.security_policies.update", "Exigir o no el segundo factor a quienes tengan el rol (RN-SEG-08, con motivo, auditado)", False),
    ("PLT", 0, "get", "/health", None, "Salud de la API: disponible sin sesión ni organización", True),
    ("TEN", 0, "get", "/catalogs/organization", "org.legal_entities.view", "Catálogos para registrar empresas: países, monedas y regímenes laborales", False),
    ("SEG", 0, "post", "/auth/logout", "-", "Cerrar sesión", False),
    ("SEG", 0, "get", "/me", "-", "Usuario actual, permisos efectivos, alcance y módulos activos", False),
    ("SEG", 0, "get", "/permissions", "identity.roles.view", "Catálogo de permisos y permisos por campo", False),
    ("TEN", 0, "get", "/tenant", "settings.organization.view", "Organización actual: datos, plan, módulos y límites", False),
    ("TEN", 0, "patch", "/tenant", "settings.organization.update", "Actualizar datos de la organización", False),
    ("SAS", 0, "get", "/platform/health", "platform.health.view", "Salud de la plataforma: colas, trabajos fallidos, webhooks, conectores", False),
    ("SAS", 0, "get", "/platform/metrics", "platform.metrics.view", "Indicadores de la consola SaaS (SAS-10), calculados desde suscripciones, consumo y auditoría, cada uno con su definición: organizaciones activas, nuevas y suspendidas, usuarios, colaboradores administrados, ingresos recurrentes mensuales y anuales por moneda y consolidados, cancelaciones, pruebas, conversiones, almacenamiento, módulos más usados e incidencias; filtros from, to y plan_id", False),
    ("SAS", 0, "post", "/platform/auth/login", None, "Consola SaaS: ingresar con correo y clave; abre la sesión de la consola con el segundo paso pendiente (siempre obligatorio)", True),
    ("SAS", 0, "post", "/platform/auth/logout", "platform", "Consola SaaS: cerrar la sesión de la consola", False),
    ("SAS", 0, "get", "/platform/me", "platform", "Consola SaaS: usuario actual, rol interno, paso del segundo factor y permisos de la consola", False),
    ("SAS", 0, "post", "/platform/auth/mfa/totp", "platform", "Consola SaaS: iniciar la configuración de la aplicación autenticadora (primer ingreso)", False),
    ("SAS", 0, "post", "/platform/auth/mfa/totp/confirm", "platform", "Consola SaaS: confirmar la aplicación autenticadora con un código; completa el ingreso", False),
    ("SAS", 0, "post", "/platform/auth/mfa/verify", "platform", "Consola SaaS: segundo paso del ingreso con el código de la aplicación autenticadora", False),
    ("SAS", 0, "get", "/platform/audit-events", "platform.audit.view", "Consola SaaS: auditoría propia de la consola (solo inserción)", False),
    ("SAS", 0, "post", "/platform/tenants/{id}/activate", "platform.tenants.reactivate", "Consola SaaS: convertir una organización en prueba en activa (ME-40 convertir)", False),
    ("SAS", 0, "post", "/platform/tenants/{id}/block", "platform.tenants.suspend", "Consola SaaS: bloquear una organización por falta de pago (con motivo; sus usuarios no ingresan)", False),
    ("SAS", 0, "get", "/platform/tenants/{id}/status-events", "platform.tenants.view", "Consola SaaS: historial inalterable de estados de la organización", False),
    ("SAS", 0, "get", "/platform/tenants/{id}/modules", "platform.subscriptions.view", "Consola SaaS: módulos comerciales de la organización (activos, en solo lectura o no contratados) y sus dependencias", False),
    ("SAS", 0, "post", "/platform/tenants/{id}/modules/{code}/activate", "platform.subscriptions.update", "Consola SaaS: activar un módulo en la organización sin migrar datos (activa también sus dependencias)", False),
    ("SAS", 0, "post", "/platform/tenants/{id}/modules/{code}/deactivate", "platform.subscriptions.update", "Consola SaaS: retirar un módulo; sus datos se conservan en solo lectura durante la transición (RN-SAS-06)", False),
    ("WEB", 0, "get", "/platform/modules", "platform.plans.view", "Consola SaaS: módulos comerciales con sus dependencias y si están a la venta (publicados) en el sitio", False),
    ("WEB", 0, "post", "/platform/modules/{code}/publish", "platform.plans.activate", "Consola SaaS: poner un módulo a la venta; el sitio deja de mostrarlo en «Próximamente» (WEB-2)", False),
    ("WEB", 0, "post", "/platform/modules/{code}/unpublish", "platform.plans.activate", "Consola SaaS: retirar un módulo de la venta; el sitio lo vuelve a mostrar en «Próximamente»", False),
    ("SAS", 0, "get", "/platform/plans/{id}/versions", "platform.plans.view", "Consola SaaS: versiones de un plan (editar un plan con suscriptores crea la siguiente y conserva la anterior para ellos)", False),
    ("SAS", 0, "get", "/platform/subscriptions/{id}/events", "platform.subscriptions.view", "Consola SaaS: historial de la suscripción, cada cambio con su autor", False),
    ("SAS", 0, "post", "/platform/subscriptions/{id}/convert", "platform.subscriptions.change_plan", "Consola SaaS: convertir una suscripción en prueba (o vencida) en activa; la organización vuelve a operar (ME-40 convertir o regularizar)", False),
    ("SAS", 0, "post", "/platform/subscriptions/{id}/cancel", "platform.tenants.cancel", "Consola SaaS: cancelar la suscripción y dar de baja la organización (con motivo; los datos se conservan, RN-SAS-10)", False),
    ("SAS", 0, "post", "/platform/subscriptions/{id}/addons", "platform.subscriptions.update", "Consola SaaS: sumar un complemento; su módulo queda activo al instante, sin migrar", False),
    ("SAS", 0, "post", "/platform/subscriptions/{id}/addons/{addonId}/remove", "platform.subscriptions.update", "Consola SaaS: quitar un complemento desde hoy; sus módulos pasan a solo lectura (RN-SAS-06)", False),
    ("SAS", 0, "get", "/platform/tenants/{id}/usage", "platform.subscriptions.view", "Consola SaaS: consumo de la organización frente a los límites de su plan (actual e historia por día; SAS-6, RN-SAS-12: solo cifras)", False),
    ("SAS", 0, "get", "/platform/subscriptions/{id}/plan-fit", "platform.subscriptions.view", "Consola SaaS: comparar el consumo actual con los límites de otro plan antes de cambiarlo (over = las altas quedarían bloqueadas hasta regularizar)", False),
    ("SAS", 0, "post", "/platform/feature-flags/{id}/archive", "platform.feature_flags.update", "Consola SaaS: archivar una bandera (deja de evaluarse; reglas y activaciones se conservan)", False),
    ("SAS", 0, "post", "/platform/feature-flags/{id}/restore", "platform.feature_flags.update", "Consola SaaS: restaurar una bandera archivada", False),
    ("SAS", 0, "get", "/platform/feature-flags/{id}/tenants", "platform.feature_flags.view", "Consola SaaS: organizaciones con activación explícita de la bandera (prevalece sobre las reglas, RN-SAS-07)", False),
    ("SAS", 0, "post", "/platform/feature-flags/{id}/tenants", "platform.feature_flags.update", "Consola SaaS: activar o desactivar la bandera para una organización (con motivo y vencimiento opcional; auditado)", False),
    ("SAS", 0, "post", "/platform/feature-flags/{id}/tenants/{tenantId}/remove", "platform.feature_flags.update", "Consola SaaS: quitar la activación explícita; la organización vuelve a seguir las reglas", False),
    ("SAS", 0, "get", "/platform/tenants/{id}/feature-flags", "platform.feature_flags.view", "Consola SaaS: resultado de cada bandera para la organización y qué regla decidió (misma evaluación que su API y su web)", False),
    # SAS-8 · Soporte auditado: a quién suplantar (solo nombre, roles y estado; RN-SAS-12) y, en la organización, su control del acceso.
    ("SAS", 0, "get", "/platform/tenants/{id}/users", "platform.support_sessions.create", "Consola SaaS: usuarios de la organización para elegir a quién suplantar en una sesión de soporte (solo nombre, roles y estado; RN-SAS-12)", False),
    ("SAS", 0, "post", "/auth/support/enter", None, "Ingresar con el enlace de un solo uso de una sesión de soporte (SAS-8): abre una sesión marcada «soporte» que caduca sola; 422 si el enlace no vale o el acceso de soporte está desactivado", True),
    ("SAS", 0, "get", "/support-access", "identity.security_policies.view", "Acceso del soporte de GestiaHR a la organización: si está habilitado, autorizaciones vigentes y sesiones de soporte con motivo, inicio y fin (SAS-8)", False),
    ("SAS", 0, "patch", "/support-access", "identity.security_policies.update", "Habilitar o desactivar por completo el acceso del soporte (desactivarlo cierra las sesiones abiertas); queda auditado", False),
    ("SAS", 0, "post", "/support-access/grants", "identity.security_policies.update", "Autorizar al soporte por un tiempo (read_only, o full para ver campos sensibles) con motivo", False),
    ("SAS", 0, "post", "/support-access/grants/{id}/revoke", "identity.security_policies.update", "Revocar una autorización al soporte antes de su vencimiento", False),
    # SAS-9 · Monitoreo: trabajos y eventos fallidos con reintento (sin datos de RRHH).
    ("SAS", 0, "get", "/platform/health/failed-jobs", "platform.health.view", "Consola SaaS: trabajos de cola fallidos (cola, error resumido, organización y fecha)", False),
    ("SAS", 0, "post", "/platform/health/failed-jobs/{id}/retry", "platform.health.manage", "Consola SaaS: reintentar un trabajo fallido (sale de la lista y vuelve a la cola); auditado", False),
    ("SAS", 0, "get", "/platform/health/outbox-events", "platform.health.view", "Consola SaaS: eventos de dominio fallidos o descartados por organización (tipo, intentos y error, sin su contenido)", False),
    ("SAS", 0, "post", "/platform/health/outbox-events/{id}/retry", "platform.health.manage", "Consola SaaS: volver a encolar un evento fallido o descartado (409 si ya no lo está); auditado", False),
    # SAS-12 · Copias de seguridad y restauración en aislado con doble aprobación (RN-SAS-09).
    ("SAS", 0, "get", "/platform/backups", "platform.backups.view", "Consola SaaS: historial de copias con resultado, tamaño, retención y restauraciones", False),
    ("SAS", 0, "post", "/platform/backups", "platform.backups.create", "Consola SaaS: lanzar una copia manual de la plataforma o de una organización (la de una organización es su exportación completa)", False),
    ("SAS", 0, "get", "/platform/backups/{id}", "platform.backups.view", "Consola SaaS: detalle de una copia y sus restauraciones", False),
    ("SAS", 0, "post", "/platform/backups/{id}/restores", "platform.backups.restore", "Consola SaaS: pedir una restauración (sandbox por defecto; a producción solo tras una restauración aislada verificada de la misma copia); espera la aprobación de otro usuario", False),
    ("SAS", 0, "get", "/platform/backup-restores", "platform.backups.view", "Consola SaaS: restauraciones pedidas, aprobadas, de prueba programada y su evidencia de verificación", False),
    ("SAS", 0, "post", "/platform/backup-restores/{id}/approve", "platform.backups.restore", "Consola SaaS: segunda confirmación de una restauración por otro usuario de la consola; la ejecuta y deja la verificación (409 si la aprueba quien la pidió)", False),
    ("SAS", 0, "post", "/platform/backup-restores/{id}/cancel", "platform.backups.restore", "Consola SaaS: cancelar una restauración pendiente de aprobación", False),
    # SAS-11 · ADR 0010 · Cobro de la suscripción: cargos, comprobante electrónico (OSE o PSE por adaptador), pagos y estado de cuenta.
    ("SAS", 0, "get", "/platform/invoices", "platform.billing.view", "Consola SaaS: comprobantes del SaaS por organización, estado y estado del comprobante electrónico", False),
    ("SAS", 0, "get", "/platform/invoices/{id}", "platform.billing.view", "Consola SaaS: comprobante con sus líneas, impuesto aplicado, constancia de aceptación o motivo del rechazo, y pagos", False),
    ("SAS", 0, "post", "/platform/subscriptions/{id}/invoices", "platform.billing.manage", "Consola SaaS: generar en borrador el cargo del periodo siguiente (o del que empieza en period_start) con los precios guardados en la suscripción y sus complementos; 409 si el periodo ya tiene cargo", False),
    ("SAS", 0, "post", "/platform/invoices/{id}/issue", "platform.billing.manage", "Consola SaaS: emitir el comprobante electrónico (impuesto del parámetro legal vigente; 422 si está por validar); lo envía al proveedor y solo queda emitido con la constancia de aceptación, un rechazo lo deja observado", False),
    ("SAS", 0, "post", "/platform/invoices/{id}/void", "platform.billing.manage", "Consola SaaS: anular con motivo un borrador o un comprobante observado (uno aceptado no se anula aquí)", False),
    ("SAS", 0, "post", "/platform/invoices/{id}/payments", "platform.billing.manage", "Consola SaaS: registrar un pago manual ({amount, currency}, fecha, medio) o uno de la pasarela (gateway_ref, verificado por el adaptador de cobro); al cubrir el total queda pagado y se regulariza la suscripción", False),
    ("SAS", 0, "get", "/platform/tenants/{id}/account-statement", "platform.billing.view", "Consola SaaS: estado de cuenta de una organización (plan, saldo por moneda, comprobantes, pagos y regla de mora)", False),
    ("SAS", 0, "get", "/billing/account", "settings.organization.view", "Estado de cuenta de la organización: plan, comprobantes electrónicos con su constancia de aceptación, pagos, saldo, próximo vencimiento y regla de mora", False),
    # SAS-13 · Configuración global, avisos de mantenimiento y registros de la consola.
    ("SAS", 0, "get", "/platform/settings", "platform.settings.view", "Consola SaaS: configuración global vigente (valor, valor por defecto y descripción de cada clave)", False),
    ("SAS", 0, "patch", "/platform/settings/{key}", "platform.settings.update", "Consola SaaS: cambiar una configuración global (validada por clave); auditado con antes y después", False),
    ("SAS", 0, "get", "/platform/notices", "platform.settings.view", "Consola SaaS: avisos de la plataforma (vigentes, programados, vencidos y cancelados)", False),
    ("SAS", 0, "post", "/platform/notices", "platform.settings.update", "Consola SaaS: publicar un aviso de mantenimiento para todas las organizaciones o las seleccionadas", False),
    ("SAS", 0, "patch", "/platform/notices/{id}", "platform.settings.update", "Consola SaaS: editar un aviso no cancelado", False),
    ("SAS", 0, "post", "/platform/notices/{id}/cancel", "platform.settings.update", "Consola SaaS: cancelar un aviso (deja de mostrarse)", False),
    ("SAS", 0, "get", "/system-notices", "-", "Avisos de la plataforma vigentes para la organización (mantenimiento e incidencias; SAS-13)", False),
    ("SAS", 0, "get", "/platform/activity-events", "platform.logs.view", "Consola SaaS: actividad de los usuarios de una organización (acción y fecha, sin datos de RRHH)", False),
    ("SAS", 0, "get", "/platform/technical-logs", "platform.logs.view", "Consola SaaS: logs técnicos estructurados (ya sin datos sensibles) filtrados por organización, usuario, nivel y fecha", False),
    ("SAS", 0, "get", "/usage", "settings.organization.view", "Consumo de la organización frente a los límites de su plan (colaboradores, administradores, empresas, almacenamiento, llamadas a la API; SAS-6)", False),
    ("PRV", 3, "post", "/provision-runs", "payroll.accounting_entries.create", "PRV-1 · Calcular (o recalcular mientras no esté contabilizada) la provisión mensual de una empresa (legal_entity_id, period_code AAAA-MM): acumulado de gratificación, bonificación extraordinaria, CTS y vacaciones con los conceptos truncos del paquete (RN-PRV-03), gasto del mes y aplicación contra lo pagado (RN-PRV-04); genera su asiento. 409 provision_posted si ya se contabilizó", False),
    ("PRV", 3, "get", "/provision-runs/{id}/reconciliation", "payroll.provisions.view", "PRV-1 · Conciliación provisión frente a pago por tipo (acumulado anterior, pagado, ajuste); el detalle por trabajador solo con permiso de sueldos", False),
    ("PRV", 3, "get", "/accounting-entries/{id}/drilldown", "payroll.accounting_entries.view", "PRV-2 · Abrir una línea del asiento (account_code, cost_center_id) hasta los conceptos y, con permiso de sueldos, los trabajadores", False),
    ("PRV", 3, "post", "/accounting-entries/{id}/reverse", "payroll.accounting_entries.create", "PRV-2 · RN-PRV-06 · Revertir un asiento exportado o contabilizado con otro asiento de debe y haber invertidos (reason). 409 si ya se revirtió o no está exportado", False),
    ("PRV", 3, "get", "/accounting-entries/{id}/exports", "payroll.accounting_entries.view", "PRV-3 · Exportaciones del asiento (archivo o API) con su estado y referencia del ERP", False),
    ("PRV", 3, "get", "/accounting-exports/{id}/download", "payroll.accounting_entries.export", "PRV-3 · Descargar el archivo contable generado con el formato elegido", False),
    ("PRV", 3, "get", "/accounting-export-templates", "payroll.accounting_entries.view", "PRV-3 · Formatos de exportación contable (columnas, separador, decimales, fecha, cabecera, detalle o resumen)", False),
    ("PRV", 3, "post", "/accounting-export-templates", "payroll.accounting_accounts.update", "PRV-3 · Definir un formato de exportación contable sin programar (name, format csv|txt, delimiter , ; | tab, decimal_separator, date_format, include_header, layout detail|summary, columns [{field, header}], is_default)", False),
    ("PRV", 3, "patch", "/accounting-export-templates/{id}", "payroll.accounting_accounts.update", "PRV-3 · Cambiar un formato de exportación contable", False),
    ("PRV", 3, "get", "/labor-cost", "payroll.accounting_entries.view", "PRV-4 · Costo laboral del mes (legal_entity_id, period AAAA-MM) por unidad; por centro de costo y trabajador solo con permiso de sueldos. Se lee de los asientos vigentes del mes: coincide con ellos", False),
    ("PRV", 3, "post", "/public/labor-cost-simulations", None, "PRV-5 · Sitio: simulador público de costo laboral (monthly_salary, labor_regime, pension_system, family_allowance, captcha_token). Corre el motor de planilla sobre un caso que se revierte (no guarda datos); cada monto trae el parámetro y la norma. Límite por dirección de red", True),
    ("LOC", 3, "post", "/contractors/{id}/engagements", "payroll.contractors.create", "LOC-1 · Contrato de servicios en borrador del prestador (title, description, starts_on, ends_on, fee, fee_basis, responsible_user_id, is_exclusive, has_fixed_schedule, org_unit_id, cost_center_id, document_id)", False),
    ("LOC", 3, "patch", "/contractor-engagements/{id}", "payroll.contractors.update", "LOC-1 · Editar el contrato de servicios: en borrador todo; activo solo responsable, indicios, descripción y documento (409 si se toca lo pactado)", False),
    ("LOC", 3, "post", "/contractor-engagements/{id}/activate", "payroll.contractors.update", "LOC-1 · Activar el contrato de servicios (exige honorario pactado); desde ahí recibe recibos", False),
    ("LOC", 3, "post", "/contractor-engagements/{id}/end", "payroll.contractors.end", "LOC-1 · Terminar el contrato de servicios (ended_on, reason): cierra su vigencia; sin renovación no recibe recibos de periodos posteriores (RN-LOC-06)", False),
    ("LOC", 3, "post", "/contractor-engagements/{id}/cancel", "payroll.contractors.update", "LOC-1 · Anular un contrato de servicios en borrador (reason)", False),
    ("LOC", 3, "post", "/contractor-engagements/{id}/renew", "payroll.contractors.create", "LOC-1 · Renovar: crea un contrato activo enlazado (starts_on, ends_on, fee…) y termina el anterior el día previo (regla 2)", False),
    ("LOC", 3, "post", "/contractors/{id}/withholding-suspensions", "payroll.contractors.update", "LOC-3 · Registrar la constancia de suspensión de retenciones de cuarta categoría (fiscal_year, reference, valid_from, valid_to, document_id); sin solapes (409)", False),
    ("LOC", 3, "post", "/contractor-withholding-suspensions/{id}/revoke", "payroll.contractors.update", "LOC-3 · Revocar la constancia de suspensión con motivo: desde ahí se retiene", False),
    ("LOC", 3, "post", "/contractor-invoices/{id}/void", "payroll.contractor_invoices.update", "LOC-2 · Anular un recibo sin pagar (reason); 409 si está en un lote de pago vigente", False),
    ("LOC", 3, "get", "/contractor-invoices/{id}/file", "payroll.contractor_invoices.view", "LOC-2 · Archivo del recibo por honorarios (PDF, XML o imagen); 409 si no tiene", False),
    ("LOC", 3, "get", "/contractor-payment-batches", "payroll.contractor_invoices.view", "LOC-3 · Lotes de pago de recibos por honorarios (mismos lotes que la planilla, tipo contractor)", False),
    ("LOC", 3, "post", "/contractor-payment-batches", "payroll.contractor_invoices.mark_paid", "LOC-3 · Armar lotes de pago con los recibos con conformidad (legal_entity_id, payment_date, invoice_ids opcional): retención a la fecha de pago, un lote por banco y moneda; 422 si alguno no tiene conformidad (RN-LOC-03), 409 si no hay qué pagar", False),
    ("LOC", 3, "get", "/contractor-payment-batches/{id}", "payroll.contractor_invoices.view", "LOC-3 · Lote de pago de recibos con sus abonos", False),
    ("LOC", 3, "post", "/contractor-payment-batches/{id}/generate", "payroll.contractor_invoices.mark_paid", "LOC-3 · Generar el archivo bancario del lote (format: genérico o plantilla del banco)", False),
    ("LOC", 3, "get", "/contractor-payment-batches/{id}/file", "payroll.contractor_invoices.mark_paid", "LOC-3 · Descargar el archivo bancario del lote; 409 si no se generó", False),
    ("LOC", 3, "post", "/contractor-payment-batches/{id}/confirm", "payroll.contractor_invoices.mark_paid", "LOC-3 · Confirmar el lote con la referencia del banco y los abonos rechazados por recibo (contractor_invoice_id, reason): los pagados quedan pagados", False),
    ("LOC", 3, "post", "/contractor-payment-batches/{id}/cancel", "payroll.contractor_invoices.mark_paid", "LOC-3 · Cancelar el lote (reason): sus recibos vuelven a estar disponibles", False),
    ("LOC", 3, "get", "/contractor-reports/fourth-category", "payroll.contractor_invoices.view", "LOC-4 · Cuarta categoría del mes: recibos pagados con su retención, totales y archivos de la PLAME para prestadores (.ps4 y .4ta) con su cuadre contra los recibos pagados", False),
    ("LOC", 3, "get", "/contractor-labor-indicators", "payroll.contractors.view", "LOC-4 · RN-LOC-05 · Indicios de relación laboral por prestador activo según las reglas de la organización, con alerta y explicación (la decisión es humana)", False),
    ("PRE", 3, "post", "/loans/{id}/refinance", "payroll.loans.update", "PRE-1 · RN-PRE-08 · Refinanciar: cierra el cronograma pendiente y crea un préstamo nuevo enlazado por el saldo (installments, first_due_on, reason)", False),
    ("PRE", 3, "post", "/loans/{id}/prepay", "payroll.loans.update", "PRE-1 · Pago anticipado total con registro (payment_reference, reason): las cuotas pendientes quedan pagadas y el préstamo pagado", False),
    ("ATS", 4, "post", "/job-requisitions/{id}/return", "recruiting.requisitions.approve", "ATS-2 · ME-05 · Devolver la vacante en aprobación a borrador con observaciones (reason obligatorio). Con flujo publicado la decisión es del flujo: 409 managed_by_flow", False),
    ("ATS", 4, "post", "/job-requisitions/{id}/cancel", "recruiting.requisitions.close", "ATS-2 · ME-05 · Cancelar la vacante desde cualquier estado abierto (reason obligatorio): retira sus ofertas del portal y de las bolsas, cancela su aprobación pendiente y devuelve la posición a vacante", False),
    ("ATS", 4, "get", "/career-site", "recruiting.requisitions.view", "ATS-3 · Configuración del portal de empleos de la organización: título, presentación, marca (color, logo, portada), metadatos y si está publicado", False),
    ("ATS", 4, "patch", "/career-site", "recruiting.career_site.update", "ATS-3 · Configurar el portal de empleos (title, intro, branding {primary_color, logo_url, cover_url}, seo {title, description}, is_published); queda auditado", False),
    ("ATS", 4, "get", "/public/careers", None, "ATS-3 · Portal público de empleos de la organización del host (sin sesión): marca y ofertas publicadas de vacantes abiertas dentro de sus fechas, con filtros (q, modality, site_id). 404 sin el módulo o con el portal apagado", True),
    ("ATS", 4, "get", "/public/careers/jobs/{slug}", None, "ATS-3 · Oferta publicada con dirección propia: descripción, requisitos, beneficios, ubicación, modalidad, rango salarial si la empresa lo publica, metadatos y datos estructurados schema.org/JobPosting. 404 si no está publicada", True),
    ("PRE", 3, "get", "/me/salary-advances", "payroll.salary_advances.view", "PRE-4 · Mis adelantos de todas mis relaciones (portal), con su estado, medio de pago y si los aprobó la política", False),
    ("PRE", 3, "get", "/me/salary-advances/available", "payroll.salary_advances.create", "PRE-4 · RN-PRE-01 · Cuánto puedo pedir de adelanto en el periodo: días devengados (sin las faltas injustificadas de la asistencia), neto estimado, tope y monto máximo de la política, lo ya otorgado, adelantos usados frente a los permitidos y medios de pago", False),
    ("PRE", 3, "post", "/me/salary-advances", "payroll.salary_advances.create", "PRE-4 · Pedir un adelanto de sueldo sobre lo devengado (amount, channel bank|wallet, period_code?): dentro del tope y de la frecuencia de la política queda aprobado sin revisión manual; fuera del tope 422 exceeds_available, sin adelantos disponibles 422 advance_frequency_exceeded", False),
    ("PRE", 3, "get", "/employments/{employment_id}/advance-balance", "payroll.salary_advances.view", "PRE-2 · Saldo pendiente del trabajador: préstamos vigentes con su próxima cuota y adelantos aún no descontados", False),
    ("PRE", 3, "get", "/payroll-periods/{id}/loan-deductions", "payroll.loans.view", "PRE-3 · Cuotas y adelantos descontados en el periodo y cuotas reprogramadas por superar el tope de descuentos (RN-PRE-04)", False),
    ("WEB", 0, "get", "/public/catalog", None, "Sitio: productos, planes públicos con módulos, límites y complementos, y estado de cada módulo", True),
    ("WEB", 0, "get", "/public/quote", None, "Sitio: cotización de un plan con complementos para cierta cantidad de colaboradores (WEB-4): subtotal, impuesto vigente y total desde los precios de la consola; agrega o avisa los módulos requeridos y no cobra lo que está en «Próximamente»", True),
    ("WEB", 0, "get", "/public/ruc/{ruc}", None, "WEB-5 · Sitio: validar un RUC (dígito verificador y si ya tiene una organización en GestiaHR); la razón social la escribe la persona", True),
    ("WEB", 0, "get", "/public/subdomains/{slug}", None, "Sitio: disponibilidad de un subdominio", True),
    ("WEB", 0, "post", "/public/signups", None, "WEB-5 · Sitio: iniciar un registro de prueba (paso cuenta: nombre, correo y consentimiento). Envía un código de verificación por correo y devuelve el token del registro (solo su hash queda en base). Antiabuso: campo trampa website, captcha_token por el puerto de captcha y límite por IP; con Idempotency-Key no crea otro registro", True),
    ("WEB", 0, "patch", "/public/signups/{token}", None, "WEB-5 · Sitio: confirmar el correo (verification_code), pedir otro código (resend_code), guardar la empresa (company: ruc, company_name, employees_range, labor_regime, subdomain; RN-WEB-06) o el plan (plan, addons, billing_cycle). 409 si el registro ya terminó", True),
    ("WEB", 0, "post", "/public/signups/{token}/complete", None, "WEB-5 · Sitio: completar el registro: crea la organización con su empresa, subdominio, administrador (invitado por correo a crear su contraseña), suscripción en prueba y módulos del plan, con el mismo servicio que la consola (RN-WEB-05). Repetirlo devuelve la misma organización. Por ahora solo prueba (mode=trial)", True),
    ("WEB", 0, "post", "/public/leads", None, "WEB-6 · WEB-7 · Sitio: formulario de contacto, partner, boletín, calculadora o lista de espera (module_code de un módulo en «Próximamente»), con consentimiento, página de origen y campaña (RN-WEB-09); confirma por correo", True),
    ("WEB", 0, "get", "/public/demo-slots", None, "WEB-6 · Sitio: horarios libres para agendar una demo desde ?from, dentro del horario de la consola y con la anticipación mínima; nunca los ya tomados", True),
    ("WEB", 0, "post", "/public/demo-bookings", None, "WEB-6 · Sitio: agendar una demo en un horario ofrecido; crea el lead con origen y consentimiento, confirma por correo con el enlace para reprogramar o cancelar y devuelve manage_token. 409 si el horario ya no está libre", True),
    ("WEB", 0, "get", "/public/demo-bookings/{token}", None, "WEB-6 · Sitio: ver la demo desde el enlace del correo (para reprogramar o cancelar)", True),
    ("WEB", 0, "post", "/public/demo-bookings/{token}/cancel", None, "WEB-6 · Sitio: cancelar (action=cancel) o reprogramar (action=reschedule con starts_at) una demo desde el enlace del correo; 409 si ya pasó o se cerró, o si el horario nuevo no está libre", True),
    ("WEB", 0, "post", "/public/chat/messages", None, "WEB-10 · Sitio: mensaje al chatbot comercial (message, session_ref opcional, locale, source_page). Responde solo con contenido público (catálogo, preguntas frecuentes, artículos y guías) por el puerto de IA, con las fuentes citadas, respuestas rápidas y la derivación a ventas, WhatsApp o formulario (handoff) cuando no sabe o hay intención de compra; nunca da precios que no estén en el catálogo publicado. Guarda la conversación con borrado por retención. 409 chat_disabled si la consola lo apagó", True),
    ("WEB", 0, "post", "/public/complaints", None, "WEB-12 · Sitio: registrar una hoja del libro de reclamaciones virtual (reclamo o queja) con los datos del consumidor, el bien contratado, el monto reclamado {amount, currency} si aplica, el detalle y el pedido. Devuelve el código correlativo y la fecha límite de respuesta (parámetro libro_reclamaciones_plazo_respuesta_dias, por validar) y envía la copia por correo. Antiabuso como los demás formularios; con Idempotency-Key no crea otra hoja", True),
    ("WEB", 0, "get", "/public/site-settings", None, "WEB-11 · Sitio: lo que el sitio necesita al cargar: política de cookies vigente (versión y categorías), identificadores de medición (solo se cargan con consentimiento), popups activos, si el chatbot está encendido con su saludo y si se muestra la prueba social", True),
    ("WEB", 0, "post", "/public/newsletter-subscriptions", None, "WEB-8 · Sitio: suscribirse al boletín (email, locale, consent, consent_purpose, source_page, utm). Doble confirmación: envía el enlace por correo y queda pendiente; repetir con un correo ya confirmado no envía nada nuevo", True),
    ("WEB", 0, "post", "/public/newsletter-subscriptions/{token}/confirm", None, "WEB-8 · Sitio: confirmar la suscripción desde el enlace del correo; 409 si se dio de baja", True),
    ("WEB", 0, "post", "/public/newsletter-subscriptions/{token}/unsubscribe", None, "WEB-8 · Sitio: darse de baja en un clic desde el enlace de cualquier correo del boletín", True),
    ("WEB", 0, "get", "/public/articles/{slug}/comments", None, "WEB-8 · Sitio: comentarios aprobados de un artículo del blog (sin el correo de quien comenta)", True),
    ("WEB", 0, "post", "/public/articles/{slug}/comments", None, "WEB-8 · Sitio: comentar un artículo (author_name, author_email, body, consent). Queda pendiente hasta que la consola lo apruebe; antiabuso como los demás formularios", True),
    ("WEB", 0, "get", "/public/testimonials", None, "WEB-13 · Sitio: prueba social publicada (testimonios, logos y cifras) del idioma pedido; solo la que tiene el permiso del cliente confirmado (RN-WEB-12)", True),
    ("WEB", 0, "post", "/platform/web-leads/{id}/contact", "platform.web_leads.update", "WEB-13 · Marcar el lead como contactado (note opcional); queda en su historial", False),
    ("WEB", 0, "post", "/platform/web-leads/{id}/qualify", "platform.web_leads.update", "WEB-13 · Marcar el lead como calificado (note opcional); queda en su historial", False),
    ("WEB", 0, "post", "/platform/web-leads/{id}/reopen", "platform.web_leads.update", "WEB-13 · Retomar un lead descartado (vuelve a nuevo); queda en su historial", False),
    ("WEB", 0, "get", "/platform/web-leads/{id}/events", "platform.web_leads.view", "WEB-13 · Historial del lead: cambios de estado y de responsable, con quién, cuándo y la nota", False),
    ("WEB", 0, "post", "/platform/web-complaints/{id}/review", "platform.web_complaints.answer", "WEB-12 · Tomar una hoja del libro de reclamaciones para revisarla (queda asignada a quien la toma)", False),
    ("WEB", 0, "get", "/platform/web-popups", "platform.web_settings.view", "WEB-11 · Popups del sitio con su disparador (salida, desplazamiento o tiempo), páginas, dispositivo, frecuencia y estado", False),
    ("WEB", 0, "post", "/platform/web-popups", "platform.web_settings.update", "WEB-11 · Crear un popup (name, trigger, trigger_value, pages, excluded_pages, device, frequency_days, locale, title, body, cta_label, cta_href). Nunca se muestra en el registro ni en el pago", False),
    ("WEB", 0, "get", "/platform/web-popups/{id}", "platform.web_settings.view", "WEB-11 · Ver un popup con sus acciones permitidas", False),
    ("WEB", 0, "patch", "/platform/web-popups/{id}", "platform.web_settings.update", "WEB-11 · Cambiar un popup; 409 si está archivado", False),
    ("WEB", 0, "post", "/platform/web-popups/{id}/pause", "platform.web_settings.update", "WEB-11 · Pausar un popup (deja de mostrarse)", False),
    ("WEB", 0, "post", "/platform/web-popups/{id}/activate", "platform.web_settings.update", "WEB-11 · Volver a mostrar un popup pausado", False),
    ("WEB", 0, "post", "/platform/web-popups/{id}/archive", "platform.web_settings.update", "WEB-11 · Archivar un popup", False),
    ("WEB", 0, "get", "/platform/web-comments", "platform.web_settings.view", "WEB-8 · Comentarios del blog por moderar (filter[status], filter[article_slug])", False),
    ("WEB", 0, "post", "/platform/web-comments/{id}/approve", "platform.web_settings.update", "WEB-8 · Aprobar un comentario: se publica en el artículo", False),
    ("WEB", 0, "post", "/platform/web-comments/{id}/reject", "platform.web_settings.update", "WEB-8 · Rechazar o retirar un comentario", False),
    ("WEB", 0, "get", "/platform/web-newsletter-subscriptions", "platform.web_settings.view", "WEB-8 · Suscripciones al boletín con su estado (pendiente, confirmada o dada de baja), origen y consentimiento", False),
    ("WEB", 0, "get", "/platform/web-testimonials", "platform.web_settings.view", "WEB-13 · Prueba social (testimonios, logos y cifras) con el permiso del cliente y su estado", False),
    ("WEB", 0, "post", "/platform/web-testimonials", "platform.web_settings.update", "WEB-13 · Crear un testimonio, logo o cifra en borrador", False),
    ("WEB", 0, "patch", "/platform/web-testimonials/{id}", "platform.web_settings.update", "WEB-13 · Cambiar un testimonio; si cambia lo que se publica, el permiso del cliente se vuelve a confirmar y deja de mostrarse", False),
    ("WEB", 0, "post", "/platform/web-testimonials/{id}/confirm-permission", "platform.web_settings.update", "WEB-13 · RN-WEB-12 · Registrar que el cliente autorizó publicarlo (permission_note: cómo y cuándo lo autorizó)", False),
    ("WEB", 0, "post", "/platform/web-testimonials/{id}/publish", "platform.web_settings.update", "WEB-13 · Publicar en el sitio; 409 permission_required sin el permiso del cliente confirmado (RN-WEB-12)", False),
    ("WEB", 0, "post", "/platform/web-testimonials/{id}/archive", "platform.web_settings.update", "WEB-13 · Retirar del sitio", False),
    ("WEB", 0, "get", "/platform/web-chat-sessions", "platform.web_settings.view", "WEB-10 · Conversaciones del chatbot (mensajes, derivación, consumo del modelo y fecha de borrado)", False),
    ("WEB", 0, "get", "/platform/web-chat-sessions/{id}", "platform.web_settings.view", "WEB-10 · Una conversación del chatbot con su transcripción y las fuentes citadas", False),
    ("WEB", 0, "get", "/platform/web-metrics", "platform.web_leads.view", "WEB-13 · Embudo del sitio en un rango (from, to): leads por tipo y estado, registros iniciados y completados, demos agendadas y realizadas, lista de espera, suscripciones al boletín, conversaciones del chatbot con derivación y reclamos abiertos o vencidos", False),
    ("WEB", 0, "get", "/platform/web-waitlist", "platform.web_leads.view", "WEB-7 · Cuántas empresas esperan cada módulo en «Próximamente» y cuántas ya fueron avisadas", False),
    ("WEB", 0, "get", "/platform/web-settings", "platform.web_settings.view", "WEB-10 · WEB-11 · Ajustes del sitio: cookies (versión de la política, categorías y vigencia del consentimiento), medición (identificadores que se cargan solo con consentimiento), chatbot (encendido, saludo por idioma, WhatsApp de ventas, retención y tope de mensajes) y prueba social", False),
    ("WEB", 0, "patch", "/platform/web-settings", "platform.web_settings.update", "Cambiar los ajustes del sitio (cookies, measurement, chatbot, social_proof); cambiar la versión de la política vuelve a pedir el consentimiento. Queda en la auditoría de la consola", False),
    ("WFL", 0, "get", "/inbox", "-", "Bandeja de pendientes del usuario actual", False),
    ("NOT", 0, "get", "/notifications", "-", "Notificaciones del usuario actual", False),
    ("NOT", 0, "post", "/notifications/read", "-", "Marcar notificaciones como leídas", False),
    ("NOT", 0, "get", "/notification-preferences", "-", "Preferencias de notificación del usuario", False),
    ("NOT", 0, "put", "/notification-preferences", "-", "Guardar preferencias de notificación", False),
    # NOT-4 · Push web: registrar un dispositivo es aceptar push; quitarlo (o que caduque) es la baja. El aviso no lleva datos.
    ("NOT", 0, "get", "/push/config", "-", "Configuración de push web: available y la clave pública VAPID con que el navegador se suscribe (null si no hay proveedor en este entorno)", False),
    ("NOT", 0, "get", "/push-devices", "-", "Dispositivos push del usuario actual (navegador, etiqueta, último uso)", False),
    ("NOT", 0, "post", "/push-devices", "-", "Registrar la suscripción push de este navegador (subscription.endpoint https, keys.p256dh, keys.auth; label opcional). Reemplaza la anterior del mismo navegador", False),
    ("NOT", 0, "post", "/push-devices/{id}/revoke", "-", "Quitar un dispositivo push propio (baja); 409 si ya estaba quitado", False),
    # ESS-6 · Reingreso rápido con PIN en el teléfono: cookie HttpOnly del dispositivo + PIN con hash; caduca y se olvida tras varios errores.
    ("ESS", 1, "get", "/auth/quick-unlock", None, "Estado del reingreso con PIN de este teléfono (available, display_name, days). Sin cookie vigente responde available=false", True),
    ("ESS", 1, "post", "/auth/quick-unlock/sign-in", None, "Reingresar con el PIN de este teléfono: abre la sesión (conserva el segundo factor solo si la sesión que activó el PIN lo superó); 422 si el PIN no coincide, 401 si el teléfono ya no tiene PIN vigente", True),
    ("ESS", 1, "post", "/auth/quick-unlock/forget", None, "Olvidar el reingreso con PIN de este teléfono (quita la cookie del dispositivo)", True),
    ("ESS", 1, "post", "/me/quick-unlock", "-", "Activar o cambiar el reingreso con PIN en este teléfono (pin y pin_confirmation, 4 a 8 dígitos no triviales); deja la cookie HttpOnly del dispositivo. 422 si la organización lo desactivó", False),
    ("WFL", 0, "post", "/approval-requests/bulk-approve", "workflow.approval_requests.approve", "Aprobar en masa solicitudes de tipos marcados como seguros (RN-WFL-12)", False),
    ("WFL", 0, "get", "/workflows/catalog", "workflow.workflows.view", "Catálogo para armar reglas: eventos disparadores con sus campos, operadores de condición y la lista cerrada de acciones (WFL-5)", False),
    ("WFL", 0, "post", "/visual-flows/{id}/publish", "workflow.workflows.activate", "Publicar el borrador del constructor (WFL-6): exige un diseño válido (sin nodos sueltos ni sin salida), materializa nodos y conexiones en una versión nueva y deja la regla asociada escuchando el disparador; lo que está en curso sigue con su versión (RN-WFL-08)", False),
    ("WFL", 0, "post", "/visual-flows/{id}/test", "workflow.workflows.update", "Modo de prueba del constructor (WFL-6): el recorrido que seguiría un caso de ejemplo sobre el borrador (o el diseño enviado), sin efectos", False),
    ("WFL", 0, "post", "/workflows/{id}/test", "workflow.workflows.update", "Probar una regla en seco con datos de ejemplo: si se cumple y qué haría cada acción, sin efectos (WFL-5)", False),
    ("NOT", 0, "get", "/notification-deliveries", "notifications.deliveries.view", "Registro de entregas por canal externo (correo, SMS, WhatsApp) con estado, propósito, canal de respaldo y error", False),
    ("NOT", 0, "post", "/notification-templates/{id}/request-approval", "notifications.templates.update", "Enviar una plantilla de WhatsApp a aprobación del proveedor (NOT-5); 409 si su estado no lo permite", False),
    ("NOT", 0, "post", "/webhooks/email", None, "Avisos del proveedor de correo (rebotes, quejas, entregas) firmados por el proveedor; un rebote marca la dirección como inválida y avisa a RRHH (NOT-3). 401 sin firma válida", True),
    ("NOT", 0, "get", "/message-channels/email", "notifications.channels.update", "Remitente de correo de la organización (el de la plataforma o uno propio), su verificación y la dirección para los avisos de rebote (NOT-3)", False),
    ("NOT", 0, "put", "/message-channels/email", "notifications.channels.update", "Usar el remitente de la plataforma o uno propio; el propio queda pendiente hasta que el proveedor lo verifique (NOT-3)", False),
    ("NOT", 0, "post", "/message-channels/email/verify", "notifications.channels.update", "Volver a pedir la verificación del remitente propio; 409 si no hay uno pendiente (NOT-3)", False),
    ("NOT", 0, "post", "/notification-deliveries/{id}/clear-bounce", "notifications.channels.update", "Reactivar la dirección de correo que rebotó en esta entrega (ya corregida); 409 si no hay rebote que reactivar (NOT-3)", False),
    ("CFG", 0, "get", "/settings", "settings.parameters.view", "Secciones de parámetros de los módulos contratados (para el centro de configuración y su buscador)", False),
    ("CFG", 0, "get", "/settings/{group}", "settings.parameters.view", "Parámetros de una sección con valor vigente, origen (empresa, organización o por defecto) e historial; ?legal_entity_id= y ?as_of=", False),
    ("CFG", 0, "put", "/settings/{group}", "settings.parameters.update", "Cambiar parámetros desde una fecha (cierra la vigencia anterior); con legal_entity_id sobrescribe solo esa empresa y value null vuelve a heredar", False),
    ("CFG", 0, "get", "/custom-fields/form", "-", "Campos personalizados del formulario de una entidad (?entity=) para quien puede verla; los sensibles solo con su permiso por campo", False),
    ("CFG", 0, "get", "/legal-entities/{id}/logo", "org.legal_entities.view", "Logo de la empresa (imagen PNG, JPEG o WebP); 404 si no tiene", False),
    ("CFG", 0, "post", "/legal-entities/{id}/logo", "org.legal_entities.update", "Subir o reemplazar el logo de la empresa (multipart, campo file; PNG, JPEG o WebP de hasta 1 MB)", False),
    ("CFG", 0, "delete", "/legal-entities/{id}/logo", "org.legal_entities.update", "Quitar el logo de la empresa", False),
    ("CFG", 0, "get", "/exchange-rates/convert", "settings.exchange_rates.view", "Convertir un monto a otra moneda con el tipo de cambio vigente a una fecha: indica el tipo aplicado, su fecha y si es referencial (RN-CFG-07: sin tipo del mismo día se usa el último anterior, o se rechaza si org.tipo_cambio_faltante = block)", False),
    ("CFG", 0, "post", "/exchange-rates/import", "settings.exchange_rates.create", "Traer de la fuente de tipos de cambio (puerto con implementación falsa en desarrollo) los tipos de una fecha y publicarlos con su fuente; por defecto los pares registrados y los de cada empresa con otra moneda. Lo ya publicado se omite: repetirla no duplica", False),
    ("CFG", 0, "get", "/catalogs", "-", "Catálogos maestros y de la organización (CFG-10): código, nombre, si la organización puede extenderlo y cantidad de elementos", False),
    ("CFG", 0, "post", "/catalogs", "settings.catalogs.update", "Crear un catálogo propio de la organización (tipos, motivos, categorías)", False),
    ("CFG", 0, "get", "/catalogs/{code}/items", "-", "Elementos de un catálogo con código estable y código oficial, etiqueta en el idioma del usuario y vigencia; ?as_of= y ?include_archived=1. Une los del catálogo maestro con los propios de la organización", False),
    ("CFG", 0, "post", "/catalogs/{code}/items", "settings.catalogs.update", "Agregar un elemento propio a un catálogo de la organización o a un catálogo maestro extensible (etiquetas por idioma)", False),
    ("CFG", 0, "patch", "/catalog-items/{id}", "settings.catalogs.update", "Cambiar etiquetas u orden de un elemento propio (el código no cambia)", False),
    ("CFG", 0, "post", "/catalog-items/{id}/archive", "settings.catalogs.update", "Archivar un elemento propio: deja de ofrecerse para registros nuevos y no se elimina (RN-CFG-09)", False),
    ("CFG", 0, "post", "/catalog-items/{id}/reactivate", "settings.catalogs.update", "Volver a ofrecer un elemento archivado", False),
    ("CFG", 0, "patch", "/me/preferences", "-", "Preferencias propias (CFG-6): idioma de la interfaz y de las notificaciones (es, en, pt); null vuelve al idioma de la organización", False),
    ("PLT", 0, "get", "/search", "-", "Búsqueda global filtrada por permisos y alcance", False),
    ("PLT", 0, "post", "/files", "-", "Crear un archivo y obtener URL de subida firmada", False),
    ("PLT", 0, "get", "/files/{id}/download-url", "-", "URL de descarga firmada de corta vida (se valida el permiso del recurso dueño)", False),
    ("RPT", 0, "get", "/exports/{id}/download", "reports.exports.view", "Descargar el archivo de una exportación propia (CSV, Excel o PDF); cuenta la descarga y la registra. Una exportación en cola o fallida responde 409 (UI-11)", False),
    # UI-12 · El tablero de tareas mueve una tarjeta de «Pendiente» a «En curso» con esta acción.
    ("WFL", 0, "post", "/tasks/{id}/start", "workflow.tasks.complete", "Empezar una tarea pendiente (pasa a en curso); la usa el tablero kanban de tareas al arrastrar la tarjeta", False),
    ("AUD", 0, "get", "/trash", "audit.trash.view", "Papelera: registros eliminados que se pueden restaurar", False),
    ("AUD", 0, "post", "/trash/{id}/restore", "audit.trash.restore", "Restaurar un registro de la papelera", False),
    ("AUD", 0, "get", "/audit-archives/{id}/entries", "audit.logs.view", "Entradas de un mes de auditoría archivado en frío, consultables hasta el fin del plazo de conservación (los campos sensibles se enmascaran sin su permiso)", False),
    ("AUD", 0, "get", "/audit-retention", "audit.logs.view", "Políticas de conservación por separado: auditoría (años y meses en línea), actividad de usuarios (días) y logs técnicos (días)", False),
    ("ORG", 1, "get", "/org-chart", "people.directory.view", "Organigrama a una fecha (ORG-6): view=units dibuja el árbol de unidades con su responsable y dotación; view=people, la línea de reporte (jefe directo por asignación o por posición jefe). Solo nombre, puesto, unidad, sede y el contacto laboral que la organización publica", False),
    ("ORG", 1, "get", "/job-profiles/{id}/versions", "org.job_profiles.view", "Versiones de la descripción del puesto (misión, funciones y requisitos), de la más reciente a la más antigua; inalterables (ORG-5)", False),
    ("ORG", 1, "get", "/legal-entities/{id}/regimes", "org.legal_entities.view", "Historia del régimen laboral de la empresa con su vigencia (valid_from / valid_to), de la más reciente a la más antigua (ORG-1)", False),
    ("POS", 1, "get", "/headcount", "org.positions.view", "Resumen de dotación: aprobadas, ocupadas, vacantes, congeladas. Con report_currency (y org.positions.budget.view) agrega totals.consolidated: los costos de todas las monedas convertidos a esa moneda con el tipo de cambio de la fecha, indicando cada tipo aplicado (CFG-7)", False),
    ("POS", 1, "get", "/positions/org-chart", "org.positions.view", "Organigrama por posiciones a una fecha (POS-7): cada plaza con su estado (ocupada, vacante, en reclutamiento, congelada), ocupantes y, por rama, plazas ocupadas sobre aprobadas; el costo proyectado de la rama solo con org.positions.budget.view", False),
    ("ORG", 1, "get", "/directory", "people.directory.view", "Directorio de personas (ORG-7): búsqueda por nombre, puesto, unidad y sede; solo nombre, puesto, unidad, sede y el contacto laboral publicado por la organización (RN-ORG-08), nunca datos personales ni sensibles", False),
    ("ORG", 1, "get", "/directory/{employment_id}", "people.directory.view", "Tarjeta de contacto (ORG-7) con su equipo: jefe directo, compañeros con el mismo jefe y reportes directos", False),
    ("HIS", 1, "get", "/employments/{employment_id}/timeline", "people.employments.view", "Línea de tiempo de la relación laboral", False),
    # HIS-2 · HIS-4 · Movimientos de personal: única vía para cambiar la asignación (aprobación, programación, corrección).
    ("HIS", 1, "get", "/employments/{employment_id}/personnel-actions", "people.assignments.view", "Movimientos de personal de una relación laboral (aplicados, programados, en aprobación, rechazados, anulados y reemplazados) con el antes y el después", False),
    ("HIS", 1, "post", "/employments/{employment_id}/personnel-actions", "people.assignments.create", "Registrar un movimiento (tipo, fecha efectiva, cambios de la asignación y motivo). Con fecha futura queda programado (RN-HIS-04); los tipos de movimientos.tipos_con_aprobacion pasan por el flujo «personnel_action»; con fecha en un periodo de planilla cerrado exige people.assignments.correct (RN-HIS-05)", False),
    ("HIS", 1, "post", "/employments/{employment_id}/personnel-actions/propose", "people.assignments.propose", "Un jefe propone un movimiento para su equipo (mismos datos que el registro): siempre pasa por el flujo «personnel_action» antes de aplicarse o programarse", False),
    ("HIS", 1, "get", "/personnel-actions", "people.assignments.view", "Movimientos de la organización dentro del alcance; por defecto los programados y en aprobación (Movimientos programados)", False),
    ("HIS", 1, "get", "/personnel-actions/{id}", "people.assignments.view", "Ver un movimiento de personal con su aprobación y su antes y después", False),
    ("HIS", 1, "patch", "/personnel-actions/{id}", "people.assignments.create", "Editar un movimiento programado antes de su fecha (fecha futura, cambios, motivo)", False),
    ("HIS", 1, "post", "/personnel-actions/{id}/cancel", "people.assignments.cancel", "Anular un movimiento programado o en aprobación antes de aplicarse (motivo obligatorio)", False),
    ("HIS", 1, "post", "/personnel-actions/{id}/correct", "people.assignments.correct", "Corregir un movimiento aplicado con los valores correctos y el motivo: crea el movimiento de corrección y el original queda reemplazado (RN-HIS-06); con fecha pasada emite employment.retroactive_change con el rango afectado", False),
    ("ESS", 1, "get", "/me/employment", "-", "Mi perfil (ESS-2): ficha propia del colaborador con datos laborales vigentes, datos personales propios (cada lectura en el registro de accesos), contactos de emergencia, solicitudes de cambio, campos que puede proponer cambiar (colaboradores.campos_editables_portal), los que esperan a RRHH y los que tienen un cambio pendiente. Solo la relación propia (RN-ESS-01)", False),
    ("ESS", 1, "get", "/me/home", "-", "Inicio del colaborador (ESS-1): relaciones propias y la elegida (RN-ESS-04), pendientes de la bandeja y tarjetas de los módulos contratados (RN-ESS-02): perfil, vacaciones, ausencias. Solo datos propios (RN-ESS-01)", False),
    ("COL", 1, "get", "/home", "-", "Vistas de inicio del usuario según su rol (RRHH, manager o colaborador) y la vista por defecto", False),
    ("COL", 1, "get", "/home/hr", "people.employments.view", "Tablero de inicio de RRHH: dotación, ingresos y ceses del mes, vencimientos y pendientes (solo tarjetas de módulos contratados)", False),
    ("MSS", 1, "get", "/home/manager", "people.team.view", "Tablero de inicio del manager: aprobaciones, ausencias y vencimientos de su equipo", False),
    ("MSS", 1, "get", "/my-team", "people.team.view", "Equipo directo e indirecto del manager", False),
    ("MSS", 1, "get", "/my-team/key-dates", "people.team.view", "Fechas clave del equipo (MSS-4): cumpleaños (solo el día; ocultables con celebraciones.mostrar_cumpleanos), aniversarios de ingreso, fin del periodo de prueba y fin de contrato (con contracts.contracts.view) de quienes reportan al usuario (RN-MSS-01). Rango de hasta 90 días; leer cumpleaños queda en el registro de accesos", False),
    ("MSS", 1, "get", "/my-team/calendar", "people.team.view", "Calendario de ausencias del equipo", False),
    ("IMP", 1, "get", "/import-types", "imports.imports.view", "Tipos de datos que el usuario puede importar: columnas con obligatoriedad, ejemplo y si son sensibles, para armar la plantilla (IMP-1)", False),
    ("IMP", 1, "get", "/imports/{id}/rows", "imports.imports.view", "Vista previa de una importación: filas con su estado, datos interpretados, errores y advertencias; ?filter[status]=valid|invalid|imported|skipped|failed", False),
    ("IMP", 1, "get", "/imports/{id}/errors/download", "imports.imports.view", "Descargar en CSV las filas con error de una importación, con el motivo por fila", False),
    # IMP-3 · Primeros pasos: cada paso se da por hecho cuando su dato existe; se salta y se retoma por acciones.
    ("IMP", 1, "get", "/setup-checklist", "imports.setup.use", "Asistente de primeros pasos (IMP-3): pasos de los módulos contratados con su estado (pending, done, skipped), la pantalla real a la que llevan, el porcentaje de avance y si el asistente se muestra (visible) u ocultó la organización (dismissed)", False),
    ("IMP", 1, "post", "/setup-checklist/dismiss", "imports.setup.use", "Ocultar (hidden=true) o volver a mostrar (hidden=false) el asistente de primeros pasos; queda en el parámetro puesta_en_marcha.omitida con vigencia y auditoría", False),
    ("IMP", 1, "post", "/setup-checklist/{code}/skip", "imports.setup.use", "Saltar un paso pendiente del asistente (un paso hecho no se salta: 409)", False),
    ("IMP", 1, "post", "/setup-checklist/{code}/reopen", "imports.setup.use", "Retomar un paso saltado del asistente", False),
    # IMP-4 · Plantillas peruanas listas para usar: paquete versionado que declara qué crea; aplicar es idempotente.
    ("IMP", 1, "get", "/setup/country-packs", "imports.setup.use", "Paquetes de configuración inicial del país de la organización (IMP-4): versión, partes con lo que crea cada una (items), cuánto ya existe (present), la pantalla donde se edita y la versión instalada", False),
    ("IMP", 1, "post", "/setup/country-packs/{code}/apply", "imports.setup.use", "Aplicar el paquete del país: crea solo lo que falta (tipos de contrato y de ausencia, feriados, plantillas, políticas de vacaciones, motivos de cese), no pisa lo editado y registra la versión instalada; responde lo creado por parte", False),
    # IMP-7 · Perfiles de origen: exportaciones de otros sistemas traducidas a los importadores de Core HR (versionados).
    ("IMP", 1, "get", "/import-profiles", "imports.imports.view", "Perfiles de origen vigentes (IMP-7): por tipo de datos, cabeceras que reconoce cada columna, equivalencias de códigos, valores por defecto, versión, si es del paquete del país o de la organización, si está «por validar» y su historia de versiones; ?filter[entity]=&filter[code]=", False),
    ("IMP", 1, "post", "/import-profiles", "imports.imports.map", "Agregar o corregir un perfil de origen como configuración: guarda una versión nueva (code, entity, name, columns, value_maps, defaults) sin tocar las anteriores; luego se usa con profile_code al mapear", False),
    ("IMP", 1, "get", "/imports/{id}/file", "imports.imports.view", "Descargar el archivo original de una importación (IMP-6); la descarga queda registrada", False),
    ("AYU", 1, "get", "/help/articles", "help.articles.view", "Artículos de ayuda visibles para el usuario (producto y organización), filtrados por rol, módulo y pantalla", False),
    ("AYU", 1, "get", "/help/articles/{id}", "help.articles.view", "Detalle de un artículo de ayuda con su versión, en el idioma del usuario o en español con translation_missing (RN-AYU-07); 404 si el usuario no puede verlo (RN-AYU-01)", False),
    ("AYU", 1, "post", "/help/articles/{id}/feedback", "help.articles.view", "Valorar un artículo («¿te sirvió?»)", False),
    ("AYU", 1, "get", "/help/search", "help.articles.view", "Búsqueda de texto completo en la ayuda visible para el usuario", False),
    ("AYU", 1, "get", "/help/screens/{screen_key}", "help.articles.view", "Artículos de una pantalla (primero su ayuda propia, después las guías que la incluyen) y sus ayudas de campo por clave (fields); 404 si la pantalla no existe o el usuario no puede abrirla", False),
    ("AYU", 1, "get", "/help/whats-new", "help.articles.view", "Novedades de versión de los módulos contratados", False),
    ("AYU", 1, "get", "/help/tours", "help.articles.view", "Recorridos guiados del usuario (uno por rol de sistema y módulo contratado) con su estado: pending, completed o skipped (AYU-7)", False),
    ("AYU", 1, "post", "/help/tours/{tour_key}/complete", "help.articles.view", "Marcar un recorrido guiado como visto o saltado", False),
    ("AYU", 1, "get", "/help/escalations", "help.escalations.view", "Consultas derivadas desde la ayuda y su estado", False),
    ("AYU", 1, "post", "/help/escalations", "help.escalations.create", "Derivar una consulta a RRHH (o a soporte de GestiaHR, solo el administrador) con la pregunta y los artículos consultados", False),
    ("AYU", 1, "get", "/help/insights", "help.insights.view", "Consultas, búsquedas sin resultado y valoración de la ayuda en la organización", False),
    ("AYU", 1, "get", "/platform/help-escalations", "platform.help_articles.view", "Consultas de soporte enviadas por administradores de las organizaciones", False),
    ("AYU", 1, "get", "/platform/help-insights", "platform.help_articles.view", "Búsquedas sin resultado y valoración de la ayuda del producto en todas las organizaciones", False),
    ("ASI", 2, "post", "/time-punches/batch", "time.punches.create", "ASI-6 · Sincronizar marcas propias hechas sin conexión (device_now y punches: [{client_id, kind, recorded_at, method?}]): conservan la hora del dispositivo, se deduplican por client_id (already_synced) y un desfase de reloj mayor que asistencia.tolerancia_reloj_minutos las deja observadas (clock_skew)", False),
    ("ASI", 2, "post", "/time-punches/{id}/correct", "time.attendance_corrections.approve", "ASI-1 · RN-ASI-01 · Corregir (punched_at, kind) o anular (annul=true) una marca con motivo (reason): crea otra marca enlazada a la original, que no cambia. Solo la última versión: una marca reemplazada, una anulación o una duplicada → 409", False),
    ("ASI", 2, "get", "/me/attendance/today", "time.punches.view", "ASI-2 · Marcas propias del día local, tiempo trabajado calculado por la API, siguiente tipo de marca sugerido y si la red actual está permitida", False),
    ("ASI", 2, "get", "/me/attendance/qr", "time.punches.create", "ASI-4 · QR personal rotativo para el kiosko: token firmado que vence en asistencia.qr_vigencia_segundos y sirve una sola vez", False),
    ("ASI", 2, "put", "/me/attendance/pin", "time.punches.create", "ASI-4 · Definir o cambiar el PIN propio del kiosko (pin y pin_confirmation, 4 a 8 dígitos); se guarda solo su hash", False),
    ("ASI", 2, "post", "/me/attendance/app-punches", "time.punches.create", "ASI-3 · Marcar desde la app (PWA, ADR 0031) con la hora del servidor: kind, latitude, longitude, accuracy_m, selfie (base64) y selfie_mime, client_id. RN-ASI-07: con asistencia.exigir_geocerca, fuera de la geocerca de la sede o del punto de trabajo de su cuadrilla queda observada (outside_geofence) y avisa al supervisor, o 422 outside_geofence si la política la rechaza. RN-ASI-08 (ADR 0036): con asistencia.exigir_selfie y consentimiento vigente la foto es obligatoria (422 selfie_required); sin consentimiento se marca sin foto (método alternativo) y enviar una foto da 422 selfie_consent_required. La detección de vida solo corre con evaluación de impacto biométrica aprobada y consentimiento", False),
    ("ASI", 2, "post", "/me/attendance/selfie-consent", "time.punches.create", "ASI-3 · RN-ASI-08 · Dar el consentimiento propio para la selfie de marcación (finalidad asistencia_selfie, con versión del texto y evidencia)", False),
    ("ASI", 2, "post", "/me/attendance/selfie-consent/revoke", "time.punches.create", "ASI-3 · RN-ASI-08 · Revocar el consentimiento para la selfie: se deja de pedir la foto y se marca por el método alternativo; 409 si no había consentimiento vigente", False),
    ("ASI", 2, "get", "/time-punches/{id}/evidence", "time.punches.view", "ASI-3 · Evidencia de una marca de la app: geocerca, detección de vida, ubicación y selfie (sensibles, x-sensitive-fields de TimePunchEvidence: latitude, longitude, accuracy_m, selfie; exigen time.punches.biometric.view y la lectura queda en data_access_logs). Una selfie ya eliminada por retención viene con selfie_available = false", False),
    ("ASI", 2, "post", "/attendance-crews/{id}/members", "time.crews.update", "ASI-5 · Asignar una persona a la cuadrilla desde valid_from: cierra su cuadrilla anterior el día previo (historia con vigencia, regla 2); 409 si ya tiene una asignación que empieza después", False),
    ("ASI", 2, "post", "/attendance-crews/{id}/members/{member_id}/end", "time.crews.update", "ASI-5 · Terminar la asignación de una persona a la cuadrilla en valid_to (no se borra); 409 si ya estaba terminada", False),
    ("ASI", 2, "get", "/me/crews", "time.punches.create_for_crew", "ASI-5 · Cuadrillas activas que supervisa quien consulta, con sus integrantes vigentes hoy y la última marca de cada uno", False),
    ("ASI", 2, "post", "/attendance-crews/{id}/punches", "time.punches.create_for_crew", "ASI-5 · El supervisor marca la entrada o salida de integrantes de su cuadrilla, uno a uno o en bloque (kind, employment_ids, latitude, longitude, accuracy_m, photo en base64 y photo_mime de la foto del grupo, client_id). Solo integrantes vigentes de la cuadrilla que supervisa (422 not_crew_member); cada marca queda con método crew y registrada por el supervisor. Idempotente por client_id (por integrante)", False),
    ("TSH", 2, "post", "/projects/{id}/tasks", "time.projects.update", "TSH-1 · Agregar una tarea o fase al proyecto (code único en el proyecto, name, billable); 409 si el código ya existe", False),
    ("TSH", 2, "patch", "/projects/{id}/tasks/{task_id}", "time.projects.update", "TSH-1 · Editar una tarea (name, billable) o desactivarla (status = inactive): una tarea inactiva no admite imputaciones", False),
    ("TSH", 2, "post", "/projects/{id}/members", "time.projects.update", "TSH-1 · Agregar un miembro que puede imputar tiempo (employment_id, role, starts_on, ends_on); 409 si ya es miembro", False),
    ("TSH", 2, "patch", "/projects/{id}/members/{member_id}", "time.projects.update", "TSH-1 · Cambiar el rol o las fechas de un miembro (ends_on termina su participación)", False),
    # LMS · Aprendizaje: lecciones, evaluación, asignación, certificados, plan anual, seguimiento y portal.
    ("LMS", 5, "post", "/courses/{id}/lessons", "learning.courses.update", "LMS-1 · LMS-2 · Agregar una lección (video, pdf, text, scorm o link; el archivo va por el servicio de archivos); sube la versión del contenido de un curso publicado (RN-LMS-05)", False),
    ("LMS", 5, "patch", "/courses/{id}/lessons/{lesson_id}", "learning.courses.update", "LMS-2 · Editar una lección", False),
    ("LMS", 5, "delete", "/courses/{id}/lessons/{lesson_id}", "learning.courses.update", "LMS-2 · Retirar una lección (queda en la versión cursada por quien ya la completó)", False),
    ("LMS", 5, "post", "/courses/{id}/lessons/reorder", "learning.courses.update", "LMS-1 · Reordenar las lecciones (lesson_ids en el nuevo orden, como queda al arrastrarlas)", False),
    ("LMS", 5, "put", "/courses/{id}/assessment", "learning.courses.update", "LMS-3 · Definir la evaluación del curso: banco de preguntas, nota mínima, intentos, orden aleatorio y retroalimentación; 409 si ya hay intentos rendidos", False),
    ("LMS", 5, "post", "/courses/{id}/assign", "learning.enrollments.create", "LMS-5 · Asignar un curso publicado a una persona, equipo, unidad, puesto, sede, empresa o a todos, con fecha límite y obligatoriedad", False),
    ("LMS", 5, "post", "/courses/{id}/remind", "learning.enrollments.update", "LMS-6 · Recordar a los inscritos pendientes del curso", False),
    ("LMS", 5, "post", "/enrollments/{id}/cancel", "learning.enrollments.update", "LMS-5 · Cancelar una inscripción pendiente, en curso o vencida (motivo)", False),
    ("LMS", 5, "post", "/course-assignment-rules/{id}/apply", "learning.enrollments.create", "LMS-5 · Aplicar la regla a la población actual (inscribe a quien aún no lo está)", False),
    ("LMS", 5, "post", "/course-assignment-rules/{id}/deactivate", "learning.enrollments.update", "LMS-5 · Desactivar la regla: deja de inscribir a nuevos ingresos o cambios de puesto", False),
    ("LMS", 5, "get", "/certificates", "learning.enrollments.view", "LMS-4 · Certificados emitidos o externos del alcance, con vigencia (filter[status]=valid|expiring|expired|revoked)", False),
    ("LMS", 5, "post", "/certificates", "learning.certificates.issue", "LMS-4 · Registrar un certificado externo (título, emisor, fechas y archivo)", False),
    ("LMS", 5, "post", "/certificates/{id}/revoke", "learning.certificates.issue", "LMS-4 · Revocar un certificado (motivo); la verificación lo muestra revocado", False),
    ("LMS", 5, "get", "/certificates/{id}/file", "learning.enrollments.view", "LMS-4 · Descargar el certificado en PDF", False),
    ("LMS", 5, "get", "/public/certificates/{code}", None, "LMS-4 · RN-LMS-09 · Verificar un certificado por su código (organización del host)", True),
    ("LMS", 5, "post", "/training-plans/{id}/items", "learning.training_plans.update", "LMS-7 · Agregar una partida al plan en borrador: curso, unidad, participantes, horas, costo, proveedor y mes", False),
    ("LMS", 5, "patch", "/training-plans/{id}/items/{item_id}", "learning.training_plans.update", "LMS-7 · Editar una partida del plan en borrador", False),
    ("LMS", 5, "post", "/training-plans/{id}/items/{item_id}/cancel", "learning.training_plans.update", "LMS-7 · Cancelar una partida", False),
    ("LMS", 5, "get", "/training-plans/{id}/suggestions", "learning.training_plans.view", "LMS-7 · Necesidades para el plan: cursos obligatorios pendientes y brechas de competencias que un curso cubre", False),
    ("LMS", 5, "get", "/training-plans/{id}/comparison", "learning.training_plans.view", "LMS-8 · Planificado frente a ejecutado por partida, curso y unidad: participantes, horas y costo con su desviación", False),
    ("LMS", 5, "post", "/training-sessions/{id}/attendance", "learning.enrollments.update", "LMS-8 · Registrar la lista de asistencia (participantes, asistió, horas) y el sustento", False),
    ("LMS", 5, "post", "/training-sessions/{id}/hold", "learning.enrollments.update", "LMS-8 · Dar por realizada la sesión: completa la inscripción de quienes asistieron y emite sus certificados", False),
    ("LMS", 5, "post", "/training-sessions/{id}/cancel", "learning.enrollments.update", "LMS-8 · Cancelar una sesión programada", False),
    ("LMS", 5, "get", "/learning-dashboard", "learning.enrollments.view", "LMS-6 · Avance de las inscripciones por unidad, curso o jefe (group_by) y lista de vencidos", False),
    ("LMS", 5, "get", "/employments/{employment_id}/learning", "learning.enrollments.view", "LMS-6 · Capacitaciones de un colaborador (ficha): inscripciones y certificados", False),
    ("LMS", 5, "get", "/me/courses", "learning.courses.view", "LMS-6 · Mis cursos asignados con su avance y el catálogo publicado disponible", False),
    ("LMS", 5, "post", "/me/courses/{course_id}/enroll", "learning.enrollments.complete", "LMS-6 · Inscribirme en un curso publicado del catálogo", False),
    ("LMS", 5, "get", "/me/enrollments/{id}", "learning.enrollments.view", "LMS-2 · Mi inscripción: lecciones con mi avance (para retomar), evaluación e intentos", False),
    ("LMS", 5, "post", "/me/enrollments/{id}/start", "learning.enrollments.complete", "ME-28 · Iniciar el curso", False),
    ("LMS", 5, "post", "/me/enrollments/{id}/lessons/{lesson_id}/progress", "learning.enrollments.complete", "LMS-2 · Guardar el avance de una lección (posición, tiempo, completada)", False),
    ("LMS", 5, "get", "/me/enrollments/{id}/lessons/{lesson_id}/content", "learning.enrollments.view", "LMS-2 · Contenido de una lección: texto, enlace o URL firmada de corta vida (sin enlace público)", False),
    ("LMS", 5, "post", "/me/enrollments/{id}/attempts", "learning.enrollments.complete", "LMS-3 · Rendir la evaluación: abre un intento con las preguntas (orden aleatorio si el curso lo pide), sin respuestas correctas", False),
    ("LMS", 5, "post", "/me/enrollments/{id}/attempts/{attempt_id}/submit", "learning.enrollments.complete", "LMS-3 · RN-LMS-01 · Enviar el intento: nota, aprobado y retroalimentación; aprobar completa el curso", False),
    ("LMS", 5, "get", "/me/certificates", "learning.enrollments.view", "LMS-4 · Mis certificados con su vigencia y código", False),
    ("LMS", 5, "get", "/me/certificates/{id}/file", "learning.enrollments.view", "LMS-4 · Descargar mi certificado en PDF", False),
    ("LMS", 4, "post", "/courses/{id}/lessons/{lesson_id}/file", "learning.courses.update", "LMS-1 · Subir el archivo de una lección de video, PDF o SCORM (multipart, campo file); queda privado y se sirve con URL firmada de vida corta", False),
    ("LMS", 4, "post", "/training-sessions/{id}/evidence", "learning.enrollments.update", "LMS-8 · Subir el sustento de una sesión programada (lista firmada, fotos o acta; multipart, campo file); 409 si ya no está programada", False),
    ("TSH", 2, "get", "/me/projects", "time.projects.view", "TSH-1 · RN-TSH-02 · Proyectos y tareas a los que quien consulta puede imputar tiempo en una fecha (date, por defecto hoy): miembro vigente de un proyecto activo, tareas abiertas", False),
    ("ONB", 4, "post", "/onboarding-templates/{id}/new-version", "onboarding.templates.create", "ONB-3 · Versión nueva en borrador de una plantilla activa, con sus tareas; al publicarse retira a la anterior. 409 si no está activa o ya tiene un borrador", False),
    ("ONB", 4, "post", "/onboarding-templates/{id}/preview", "onboarding.templates.view", "ONB-3 · Probar la plantilla con un ingreso de ejemplo (hire_date, manager_employment_id, buddy_employment_id): fechas y responsables que tendrían sus tareas; no guarda nada", False),
    ("ONB", 4, "post", "/onboarding-processes/{id}/pause", "onboarding.processes.create", "ME-08 · Pausar un proceso en curso con motivo (reason): suspende plazos", False),
    ("ONB", 4, "post", "/onboarding-processes/{id}/resume", "onboarding.processes.create", "ME-08 · Reanudar un proceso pausado: las fechas de las tareas pendientes se corren lo que duró la pausa", False),
    ("ONB", 4, "post", "/onboarding-processes/{id}/tasks/{task_id}/complete", "onboarding.processes.complete_task", "ONB-4 · El responsable completa su tarea (note opcional); RRHH con onboarding.processes.complete también. Recalcula el avance ponderado (RN-ONB-05). 403 si la tarea es de otra persona", False),
    ("ONB", 4, "post", "/onboarding-processes/{id}/tasks/{task_id}/skip", "onboarding.processes.complete", "ONB-4 · Omitir una tarea con motivo (reason); una tarea de cumplimiento deja constancia (RN-ONB-09)", False),
    ("ONB", 4, "post", "/onboarding-processes/{id}/resend-invitation", "onboarding.processes.create", "ONB-1 · Reenviar el enlace personal de pre-ingreso: el anterior deja de valer y la sesión se cierra", False),
    ("ONB", 4, "get", "/onboarding-processes/{id}/preboarding", "onboarding.processes.review_preboarding", "ONB-2 · Lo que entregó el futuro colaborador (identidad, datos personales, contacto de emergencia, cuenta de pago, documentos) y la revisión de cada sección con quién y cuándo; la lectura queda en data_access_logs", False),
    ("ONB", 4, "post", "/onboarding-processes/{id}/preboarding/review", "onboarding.processes.review_preboarding", "ONB-2 · Aprobar u observar una sección (section: personal, emergency_contact, bank_account; decision: approve u observe; reason obligatorio al observar): lo observado vuelve al futuro colaborador con el motivo", False),
    ("ONB", 4, "post", "/onboarding-processes/{id}/preboarding/documents/{document_id}/review", "onboarding.processes.review_preboarding", "ONB-2 · Aprobar u observar un documento del pre-ingreso (decision, reason al observar)", False),
    ("ONB", 4, "get", "/onboarding-processes/{id}/preboarding/documents/{document_id}/file", "onboarding.processes.review_preboarding", "ONB-2 · Archivo de un documento del pre-ingreso (la descarga queda registrada)", False),
    ("ONB", 4, "post", "/onboarding-processes/{id}/confirm-hire", "onboarding.processes.start", "ONB-2 · Confirmar el alta con todo aprobado: crea la relación laboral por el mismo caso de uso del ingreso (COL-2, emite employee.hired), pasa dirección, contacto y cuenta a la ficha y los documentos al legajo (base_salary y pay_frequency opcionales con people.employments.salary.edit; employee_code opcional). 422 preboarding_not_validated con lo pendiente", False),
    ("ONB", 4, "get", "/onboarding-dashboard", "onboarding.processes.view", "ONB-5 · Tablero de onboarding: procesos por estado, avance de los que están en curso (sobre las tareas obligatorias) y los atrasados con su causa (tareas obligatorias vencidas o hitos sin registrar). Alcance por empresa", False),
    ("ONB", 4, "post", "/onboarding-processes/{id}/checkpoints/{checkpoint_id}/hold", "onboarding.processes.complete_task", "ONB-5 · Registrar el seguimiento de un hito (30, 60 o 90 días) con sus notas (notes): el jefe vigente del nuevo colaborador o RRHH. 409 si ya está registrado o el proceso no está en curso", False),
    ("ONB", 4, "get", "/me/onboarding", "onboarding.processes.complete_task", "ONB-5 · Mi onboarding: avance propio (sobre las obligatorias), mis tareas e hitos de seguimiento; data null si no tengo un proceso", False),
    ("FBK", 4, "post", "/one-on-one-series/{id}/close", "performance.one_on_ones.update", "FBK-1 · Cerrar la serie 1:1 con motivo (reason); las reuniones programadas se cancelan. También se cierra sola si cambia el jefe (RN-FBK-04). 409 si ya está cerrada", False),
    ("FBK", 4, "post", "/one-on-ones/{id}/items", "performance.one_on_ones.update", "FBK-1 · FBK-2 · Agregar un tema, nota o compromiso (kind: topic | note | commitment, content, is_private; el compromiso lleva owner_employment_id del jefe o del colaborador y due_on). Lo privado solo lo ve su autor (RN-FBK-01). 409 si la reunión no está programada o la serie está cerrada", False),
    ("FBK", 4, "post", "/one-on-one-items/{id}/complete", "performance.one_on_ones.update", "FBK-2 · Marcar un compromiso como cumplido. 409 si no es compromiso o ya está cerrado", False),
    ("FBK", 4, "post", "/one-on-one-items/{id}/drop", "performance.one_on_ones.update", "FBK-2 · Descartar un compromiso. 409 si no es compromiso o ya está cerrado", False),
    ("FBK", 4, "get", "/me/one-on-one-commitments", "performance.one_on_ones.view", "FBK-2 · Mis compromisos abiertos de reuniones 1:1 (como responsable o como autor), con su vencimiento; los privados ajenos no aparecen", False),
    ("FBK", 4, "post", "/feedback-requests/{id}/decline", "performance.feedback.create", "FBK-3 · Quien recibió la solicitud la declina con motivo (reason). 403 si no es a quien se pidió; 409 si ya se respondió o declinó", False),
    ("FBK", 4, "get", "/conversation-usage", "performance.feedback.view_usage", "FBK-3 · RN-FBK-05 · Indicadores de uso de 1:1 y feedback desde ?since (por defecto 90 días): series activas, reuniones realizadas y canceladas, compromisos abiertos, cumplidos y vencidos, feedback por tipo y solicitudes; nunca contenido. Alcance del permiso", False),
    ("ONB", 4, "get", "/probation-reviews", "onboarding.processes.complete_task", "ONB-6 · Evaluaciones del periodo de prueba: el jefe ve las de su equipo; RRHH (onboarding.processes.view), las de su alcance. Filtro filter[status] (pending, submitted, decided, cancelled). Cada una trae el fin del periodo de prueba, días que faltan, recomendación, decisión con su autor y allowed_actions para quien consulta", False),
    ("ONB", 4, "get", "/probation-reviews/{id}", "onboarding.processes.complete_task", "ONB-6 · Evaluación del periodo de prueba con su formulario breve (form: secciones de preguntas del formulario de DES-2 configurado en la plantilla de onboarding, con su escala) y las respuestas", False),
    ("ONB", 4, "post", "/probation-reviews/{id}/submit", "onboarding.processes.complete_task", "ONB-6 · El jefe envía la evaluación: answers [{question_id, value}], recommendation (confirm | terminate) y comment. Valida obligatorias y escala (422); cierra la tarea del onboarding y avisa a RRHH. 403 si no es el jefe; 409 si ya se envió", False),
    ("ONB", 4, "post", "/probation-reviews/{id}/decide", "onboarding.processes.complete", "ONB-6 · RRHH registra la decisión (decision: confirm | terminate) con su motivo (reason); queda el autor y la fecha. No cesa ni confirma nada por sí sola: la salida se inicia en offboarding. 409 si ya está decidida o cancelada", False),
    ("ONB", 4, "post", "/probation-reviews/{id}/cancel", "onboarding.processes.complete", "ONB-6 · RRHH cancela la evaluación con motivo (reason), por ejemplo si la relación laboral terminó antes; omite la tarea del onboarding. 409 si ya está decidida o cancelada", False),
    ("ONB", 4, "get", "/preboarding/{token}", "public", "ONB-1 · Portal de pre-ingreso: saludo, empresa, fecha de ingreso y estado del expediente del enlace personal (404 si no existe o venció). La organización se resuelve por el host", True),
    ("ONB", 4, "post", "/preboarding/{token}/verification-code", "public", "ONB-1 · El futuro colaborador indica su documento (document_type, document_number); si coincide recibe un código de un solo uso en su correo personal (422 si no coincide)", True),
    ("ONB", 4, "post", "/preboarding/{token}/session", "public", "ONB-1 · Código correcto → sesión temporal del expediente (session_token, expires_at) que se envía en la cabecera X-Preboarding-Session. 422 code_expired si venció o se agotaron los intentos", True),
    ("ONB", 4, "get", "/preboarding/{token}/form", "public", "ONB-1 · El expediente propio con lo ya cargado, observaciones de RRHH y documentos pedidos (exige X-Preboarding-Session; 401 sin sesión)", True),
    ("ONB", 4, "put", "/preboarding/{token}/form", "public", "ONB-1 · Guardar secciones del expediente (personal con birth_date, nationality_code, marital_status, mobile_phone, personal_email y address; emergency_contact; bank_account). Una sección aprobada o en revisión no se cambia (409 section_locked)", True),
    ("ONB", 4, "post", "/preboarding/{token}/documents/{code}", "public", "ONB-1 · Subir un documento pedido (file_base64, file_name, mime pdf, png o jpg); 409 si ya fue aprobado o está en revisión", True),
    ("ONB", 4, "post", "/preboarding/{token}/submit", "public", "ONB-1 · Enviar el expediente a revisión de RRHH; 422 preboarding_incomplete con lo que falta", True),
    ("ASI", 2, "post", "/punch-devices/{id}/rotate-token", "time.devices.update", "ASI-4 · ASI-7 · Rotar la credencial del dispositivo: devuelve device_token una sola vez; la anterior deja de servir", False),
    ("ASI", 2, "get", "/punch-devices/{id}/user-maps", "time.devices.view", "ASI-7 · Identificadores del reloj mapeados a relaciones laborales", False),
    ("ASI", 2, "post", "/punch-devices/{id}/user-maps", "time.devices.update", "ASI-7 · Mapear (o cambiar) un identificador del reloj (device_user_id) a una relación laboral (employment_id)", False),
    ("ASI", 2, "post", "/punch-devices/{id}/punch-file", "time.devices.update", "ASI-7 · Cargar el archivo de marcas descargado del reloj (multipart file, formato del conector del dispositivo): mismo resultado que la API; resumen received, recorded, already_received, duplicates, unmatched y rejected", False),
    ("ASI", 2, "get", "/attendance-unmatched-punches", "time.devices.view", "ASI-7 · Bandeja de marcas de reloj con identificador sin mapear (por defecto, pendientes)", False),
    ("ASI", 2, "post", "/attendance-unmatched-punches/{id}/resolve", "time.attendance_corrections.approve", "ASI-7 · Resolver una marca sin mapear asignándole la relación laboral (employment_id); con remember=true guarda el mapeo y resuelve las demás pendientes del mismo identificador. Solo pendientes (409)", False),
    ("ASI", 2, "post", "/attendance-unmatched-punches/{id}/discard", "time.attendance_corrections.approve", "ASI-7 · Descartar una marca sin mapear (reason opcional). Solo pendientes (409)", False),
    ("ASI", 2, "get", "/kiosk/{device_id}", None, "ASI-4 · Kiosko (sin sesión, credencial del dispositivo en X-Device-Token): nombre, sede, zona horaria y hora del servidor. Dispositivo de otra organización → 404; credencial inválida → 401; deshabilitado o módulo apagado → 403", True),
    ("ASI", 2, "post", "/kiosk/{device_id}/punches", None, "ASI-4 · Marcar en el kiosko con QR (qr_token) o con documento y PIN (document_type, document_number, pin); kind opcional (se alterna). Responde solo nombre de pila, tipo y hora. PIN bloqueado tras intentos → 409 pin_locked", True),
    ("ASI", 2, "post", "/attendance-periods/{period}/close", "time.attendance_days.close", "ASI-8 · RN-ASI-13 · Cerrar la asistencia de un periodo de planilla ({period} = id del periodo): recalcula los días del corte (attendance_from/to) de la población del grupo y los bloquea; ya cerrada → 409", False),
    # ASI-8 · ASI-9 · ASI-10 · Cálculo diario, incidencias, regularizaciones, cierre, tablero y registro legal.
    ("ASI", 2, "post", "/attendance-days/recalculate", "time.attendance_days.recalculate", "ASI-8 · Recalcular un rango de fechas (from, to: hasta 62 días; employment_id opcional) de las relaciones del alcance; no pasa de hoy. Los días de un periodo cerrado no cambian (locked). Devuelve employments, days, changed y locked", False),
    ("ASI", 2, "get", "/attendance-incidents", "time.attendance_days.view", "ASI-9 · Incidencias por día (filter[date|from|to|employment_id|kind|status], por defecto abiertas): el jefe ve las de su equipo, RRHH las de la organización y el colaborador las propias", False),
    ("ASI", 2, "get", "/attendance-corrections", "time.attendance_days.view", "ASI-9 · Regularizaciones de marcas del alcance (filter[status|employment_id|mine])", False),
    ("ASI", 2, "post", "/attendance-corrections", "time.attendance_corrections.create", "ASI-9 · ME-14 · Pedir la regularización de una marca (kind: missing_punch con proposed_kind y proposed_punched_at; wrong_time, wrong_kind o annul con target_punch_id; reason y evidence_file_id opcional). Sin employment_id es la propia. Con flujo «attendance_correction» publicado lo aprueba el motor (WFL-2). Asistencia cerrada (RN-ASI-13) o ya pendiente → 409", False),
    ("ASI", 2, "get", "/attendance-corrections/{id}", "time.attendance_days.view", "ASI-9 · Ver una regularización con su estado, la marca resultante y la aprobación", False),
    ("ASI", 2, "post", "/attendance-corrections/{id}/approve", "time.attendance_corrections.approve", "ASI-9 · Aprobar (reason opcional): inserta la marca correctiva enlazada a la original (o la marca omitida) y recalcula el día. Nadie aprueba las propias (403); con flujo → 409 managed_by_flow", False),
    ("ASI", 2, "post", "/attendance-corrections/{id}/reject", "time.attendance_corrections.approve", "ASI-9 · Rechazar con motivo (reason). Nadie rechaza las propias (403); con flujo → 409 managed_by_flow", False),
    ("ASI", 2, "post", "/attendance-corrections/{id}/cancel", "time.attendance_corrections.create", "ASI-9 · Cancelar una regularización pendiente (solo quien la pidió)", False),
    ("ASI", 2, "get", "/attendance-periods/{period}", "time.attendance_days.view", "ASI-8 · Estado de la asistencia de un periodo de planilla: corte, cerrada o no, días calculados, faltas, marcas incompletas, tardanzas, sobretiempo e incidencias abiertas por tipo", False),
    ("ASI", 2, "post", "/attendance-periods/{period}/reopen", "time.attendance_days.reopen", "ASI-8 · RN-ASI-13 · Reabrir con motivo (reason) la asistencia cerrada de un periodo; solo si el periodo de planilla sigue abierto (409 payroll_period_closed)", False),
    ("ASI", 2, "get", "/attendance-dashboard", "time.attendance_days.view", "ASI-10 · Tablero del día (?date, ?site_id, ?legal_entity_id): presentes, ausentes, tardanzas, con licencia y sin marcar, por sede y por persona, en el alcance de quien consulta", False),
    ("ASI", 2, "get", "/attendance-legal-register", "time.attendance_days.export_legal", "ASI-10 · RN-ASI-02 · Registro de control de asistencia (DS 004-2006-TR) desde el registro inalterable (?from, ?to: hasta 31 días; ?legal_entity_id, ?employment_id): razón social, RUC, trabajador, documento, fecha, ingreso, salida, horas, sobretiempo y bitácora de correcciones con su motivo. Fuera del plazo de conservación (asistencia_conservacion_anios) → 422. Exportable con /exports (resource attendance_legal_register)", False),
    # BHO-1 · BHO-2 · Sobretiempo calificado y decisión sobre el detectado sin autorización.
    ("BHO", 2, "get", "/overtime-records", "time.overtime_requests.view", "BHO-2 · Sobretiempo calificado por día y tramo (tier1, tier2, holiday, rest_day) con su explicación (filter[status]: por defecto pending, el que espera decisión del jefe; filter[employment_id|from|to])", False),
    ("BHO", 2, "get", "/time-bank-balances", "time.time_bank.view", "BHO-3 · Saldo de la bolsa por persona con movimientos (balance_minutes = suma del libro), disponible (menos las compensaciones en trámite), lo que vence en 30 días (expiring_minutes, next_expiry) y los lotes con saldo (lots: id, work_date, tier, expires_on, minutes, remaining). filter[employment_id] opcional", False),
    ("BHO", 2, "get", "/me/time-bank", "time.time_bank.view", "BHO-3 · BHO-4 · Mi bolsa de horas: saldo, disponible, lo que vence pronto, lotes con saldo y últimos movimientos (movements)", False),
    ("BHO", 2, "get", "/overtime-report", "time.overtime_requests.view", "BHO-5 · Sobretiempo por grupo (group_by: org_unit, legal_entity o site; from y to obligatorios, hasta 366 días): personas, minutos pagados (paid_minutes), compensados en bolsa (banked_minutes), pendientes de decisión (pending_minutes), rechazados, usados en descansos (bank_used_minutes), pagados al vencer (bank_expired_paid_minutes) y saldo de la bolsa al cierre del rango. Se exporta con /exports (resource overtime_report)", False),
    ("BHO", 2, "post", "/overtime-records/approve", "time.overtime_requests.approve", "BHO-1 · RN-BHO-01 · Reconocer el sobretiempo detectado sin autorización de un día (employment_id, date, minutes opcional, compensation pay|time_bank, reason): queda como solicitud posterior aprobada y el día se vuelve a calificar. Sin pendiente → 409; las propias → 403", False),
    ("BHO", 2, "post", "/overtime-records/reject", "time.overtime_requests.reject", "BHO-1 · Rechazar con motivo el sobretiempo detectado sin autorización de un día (employment_id, date, minutes opcional, reason): no se paga ni se acredita. Sin pendiente → 409; las propias → 403", False),
    # TUR-1 · Horarios: restaurar, límites legales y horario de cada trabajador con vigencia.
    ("TUR", 2, "post", "/work-schedules/{id}/restore", "time.schedules.archive", "Restaurar un horario archivado", False),
    ("TUR", 2, "get", "/work-schedule-legal-limits", "time.schedules.view", "Jornada máxima diaria y semanal y descanso mínimo entre jornadas a una fecha (?as_of, ?labor_regime_code), en minutos, cada uno con su estado de validación (parámetros legales, RN-TUR-01, RN-TUR-02)", False),
    ("TUR", 2, "get", "/employments/{employment_id}/work-schedules", "time.schedules.view", "Historia de horarios del trabajador con vigencia (más reciente primero), con la exención de marcación", False),
    ("TUR", 2, "post", "/employments/{employment_id}/work-schedules", "time.schedules.update", "Asignar un horario al trabajador desde una fecha (work_schedule_id, effective_from, attendance_exempt, reason): cierra el vigente el día anterior (regla 2); 409 si ya hay un cambio en esa fecha o uno futuro", False),
    ("TUR", 2, "get", "/employments/{employment_id}/time-policy", "time.schedules.view", "Política de tiempo aplicable al trabajador en una fecha (?date) y el nivel del que se hereda: unidad (y sus padres), sede, empresa u organización (TUR-2)", False),
    ("TUR", 2, "get", "/employments/{employment_id}/expected-days", "time.schedules.view", "Lo que se espera del trabajador cada día del rango (?from, ?to): turno publicado, horario con vigencia o el de su política (RN-TUR-07); tramos, minutos, descanso, feriado (RN-TUR-08) y tolerancia. Es el mismo puerto ScheduledWork que usa asistencia", False),
    # TUR-2 · Versiones de una política.
    ("TUR", 2, "get", "/time-policies/{id}/versions", "time.schedules.view", "Vigencias de la política de ese nivel, de la más reciente a la más antigua", False),
    # TUR-3 · TUR-5 · Restaurar turnos y patrones; aplicar un patrón a un grupo.
    ("TUR", 2, "post", "/shifts/{id}/restore", "time.shifts.archive", "Restaurar un turno archivado", False),
    ("TUR", 2, "post", "/shift-patterns/{id}/restore", "time.shifts.archive", "Restaurar un patrón archivado", False),
    ("TUR", 2, "post", "/shift-patterns/{id}/apply", "time.shift_assignments.create", "Aplicar el patrón a un grupo en un rango (from, to, start_day, employment_ids | org_unit_id | site_id). Sin confirm informa personas, días, asignaciones y conflictos; con confirm=true lo deja en borrador. Los días con turno publicado no se tocan", False),
    # TUR-4 · TUR-5 · Planificador, asignación masiva, copia de un periodo y publicación.
    ("TUR", 2, "get", "/shift-planner", "time.shift_assignments.view", "Planificador por personas y días (?from, ?to, ?filter[org_unit_id], ?filter[site_id], ?filter[employment_id]): turno de cada día, ausencias y vacaciones aprobadas, feriados, alertas de jornada y descanso, horas planificadas frente a la jornada y cobertura frente al mínimo de la unidad (RN-TUR-01 a RN-TUR-08)", False),
    ("TUR", 2, "post", "/shift-assignments/bulk", "time.shift_assignments.create", "Asignación masiva de un turno (o descanso) a un grupo en un rango, opcionalmente solo ciertos días de la semana (weekdays). Sin confirm informa personas, días y conflictos; con confirm=true lo deja en borrador", False),
    ("TUR", 2, "post", "/shift-assignments/copy", "time.shift_assignments.create", "Copiar lo planificado de un periodo (source_from, source_to) a partir de target_from para un grupo, en borrador, con la misma vista previa (confirm)", False),
    ("TUR", 2, "post", "/shift-assignments/publish", "time.shift_assignments.publish", "Publicar los borradores del rango (from, to) de un grupo: rigen para asistencia (RN-TUR-04) y cada trabajador recibe su aviso", False),
    # TUR-6 · Mi horario e intercambios entre compañeros.
    ("TUR", 2, "get", "/me/schedule", "time.shift_assignments.view", "Mi horario (?from, ?to; por defecto dos semanas): por día, el turno publicado o el horario, tramos, descanso y feriado. Los borradores no se muestran (RN-TUR-04)", False),
    ("TUR", 2, "get", "/me/schedule/swap-candidates", "time.shift_assignments.swap", "Compañeros de mi unidad con un turno publicado distinto el día de mi turno (?shift_assignment_id), para proponer un intercambio", False),
    ("TUR", 2, "post", "/shift-swap-requests", "time.shift_assignments.swap", "Proponer a un compañero intercambiar mi turno publicado por el suyo del mismo día (requester_assignment_id, counterpart_assignment_id, reason); 409 si alguno ya tiene un intercambio en curso", False),
    ("TUR", 2, "post", "/shift-swap-requests/{id}/accept", "time.shift_assignments.swap", "El compañero acepta: se validan ausencias, jornada y descanso con los turnos intercambiados y entra al flujo de aprobación «shift_swap» (WFL-2)", False),
    ("TUR", 2, "post", "/shift-swap-requests/{id}/decline", "time.shift_assignments.swap", "El compañero declina el intercambio (reason)", False),
    ("TUR", 2, "post", "/shift-swap-requests/{id}/cancel", "time.shift_assignments.swap", "Quien lo pidió retira el intercambio (también anula la aprobación en curso)", False),
    ("CFG", 0, "get", "/calendar", "time.calendar.view", "Calendario central de RRHH (CFG-8): elementos entre from y to de las fuentes de los módulos contratados que el usuario puede ver (feriados, tareas y las que sumen los módulos), cada uno con el enlace a su registro", False),
    # PER-1 · Grupos, población y acciones del periodo que no son de cálculo.
    ("PER", 3, "post", "/payroll-groups", "payroll.payroll_groups.update", "Crear un grupo de planilla de una empresa (code, name, legal_entity_id, pay_frequency, currency, payment_day, cutoff_day, labor_regime_code); 409 si el código ya existe", False),
    ("PER", 3, "patch", "/payroll-groups/{id}", "payroll.payroll_groups.update", "Editar nombre, días de pago y corte, régimen o estado del grupo", False),
    ("PER", 3, "post", "/payroll-groups/{id}/members", "payroll.payroll_groups.update", "Asignar un trabajador de la empresa al grupo desde una fecha (cierra su pertenencia anterior); sin miembros explícitos el grupo incluye a toda la empresa", False),
    ("PER", 3, "get", "/payroll-periods/{id}/population", "payroll.periods.view", "Población del periodo: relaciones del grupo con vínculo en alguna fecha del periodo", False),
    ("PER", 3, "post", "/payroll-periods/{id}/close-incidents", "payroll.periods.calculate", "Cerrar la recepción de incidencias del periodo (abierto → incidencias cerradas)", False),
    ("PER", 3, "post", "/payroll-periods/{id}/reopen-incidents", "payroll.periods.calculate", "Volver a recibir incidencias (incidencias cerradas → abierto)", False),
    ("PER", 3, "post", "/payroll-periods/{id}/reopen-calculation", "payroll.periods.calculate", "Volver a calcular un periodo aprobado (invalida la aprobación); exige motivo", False),
    # PER-2 · Visto bueno de incidencias manuales sobre el monto del parámetro (RN-PER-10) y carga masiva.
    ("PER", 3, "post", "/payroll-incidents/{id}/approve", "payroll.incidents.approve", "Dar visto bueno a una incidencia pendiente para que entre al cálculo", False),
    ("PER", 3, "post", "/payroll-incidents/{id}/reject", "payroll.incidents.approve", "Rechazar una incidencia pendiente con motivo", False),
    ("PER", 3, "post", "/payroll-periods/{id}/incidents/bulk", "payroll.incidents.create", "Carga masiva de incidencias del periodo (rows: employment_id o employee_code, concept_code, quantity, rate, amount, notes); todo o nada, con el error de cada fila", False),
    # PER-3 · Consumo de ausencias y vacaciones con corte registrado; lo posterior al corte entra como diferencia al periodo siguiente.
    ("PER", 3, "post", "/payroll-periods/{id}/consume-time", "payroll.incidents.create", "Tomar ausencias y vacaciones del periodo hasta la fecha de corte: crea o actualiza sus incidencias, registra el corte y trae como diferencia lo ocurrido después del corte del periodo anterior", False),
    ("PER", 3, "get", "/employments/{employment_id}/fifth-category-summary", "payroll.fifth_category_ledger.view", "PER-11 · Resumen del ejercicio (?fiscal_year) del libro de quinta del trabajador: retención vigente de cada mes (última secuencia, sin corridas descartadas) y su acumulado, acumulados traídos del sistema anterior (PER-12) y conciliación con las boletas de los periodos cerrados (closed_payslips frente a closed_ledger, reconciled). Montos sensibles con registro de accesos", False),
    ("PER", 3, "get", "/payroll-opening-balances", "payroll.incidents.view", "PER-12 · Acumulados del ejercicio traídos del sistema anterior (saldos de apertura por trabajador con fecha de corte y sustento) para revisarlos contra el reporte de origen; entran y se revierten con la importación payroll_balances. El monto viaja con payroll.results.view", False),
    ("PER", 3, "get", "/payroll-periods/{id}/parallel-comparisons", "payroll.periods.view", "PER-13 · Comparaciones de la planilla en paralelo del periodo (historia): corrida comparada, sistema anterior, tolerancia, estado (open, ready), resumen (trabajadores, diferencias, sin explicar; totales por concepto solo con payroll.results.view) e informe archivado", False),
    ("PER", 3, "post", "/payroll-periods/{id}/parallel-comparisons", "payroll.periods.calculate", "PER-13 · Compara la corrida vigente del periodo con los resultados del sistema anterior importados (legacy_payroll_results) por trabajador y concepto. Las diferencias dentro de la tolerancia (nomina.paralelo_tolerancia o la indicada) quedan como redondeo explicado; 409 no_payroll_run sin corrida vigente y 409 no_legacy_results sin importación", False),
    ("PER", 3, "get", "/payroll-parallel-comparisons/{id}", "payroll.periods.view", "PER-13 · Comparación con sus diferencias por trabajador y concepto dentro del alcance; legacy_amount, product_amount y difference son sensibles (payroll.results.view, registrados en data_access_logs). filter[explained]=0|1", False),
    ("PER", 3, "get", "/payroll-parallel-comparisons/{id}/download", "payroll.periods.view", "PER-13 · Informe de la comparación en CSV (exige además payroll.results.view)", False),
    ("PER", 3, "post", "/payroll-parallel-comparisons/{id}/mark-ready", "payroll.periods.calculate", "PER-13 · Marca la comparación como lista y archiva el informe; 409 unexplained_differences si queda alguna diferencia sin explicar, 409 invalid_transition si no está abierta", False),
    ("PER", 3, "post", "/payroll-parallel-comparisons/{id}/reopen", "payroll.periods.calculate", "PER-13 · Reabre una comparación lista para revisar de nuevo sus explicaciones", False),
    ("PER", 3, "post", "/payroll-parallel-differences/{id}/explain", "payroll.periods.calculate", "PER-13 · Clasifica una diferencia (input, parameter, rule, rounding) con comentario (obligatorio salvo redondeo); 409 si la comparación ya está lista", False),
    ("CUM", 2, "get", "/payroll-obligations", "payroll.periods.view", "CUM-9 · Tablero mínimo de obligaciones de planilla de la empresa (PLAME, AFPnet, T-Registro, depósito de CTS, pago de gratificación, contratos por vencer, umbral del comité de SST): vencimiento calculado con parámetros legales con vigencia, estado (met, pending, due_soon, overdue, no_data, attention, not_applicable), evidencia, explicación, parámetro faltante y responsable", False),
    ("CUM", 2, "put", "/payroll-obligations/{code}/responsible", "payroll.payroll_groups.update", "CUM-9 · Asigna el responsable de una obligación de planilla en una empresa (recibe los avisos de vencimiento NOT-2)", False),
    ("PER", 3, "get", "/payroll-periods/{id}/time-summary", "payroll.periods.view", "Corte de tiempo del periodo por trabajador: lo tomado, lo que quedó fuera de corte y las diferencias desde el corte", False),
    ("PER", 3, "get", "/payroll-periods/{id}/variance", "payroll.periods.view", "Comparación contra el periodo anterior y anomalías explicadas", False),
    # PER-7 · Anomalías explicadas (revisar o descartar con nota) y umbrales de variación por empresa y concepto.
    ("PER", 3, "get", "/payroll-periods/{id}/anomalies", "payroll.periods.view", "Anomalías de la corrida vigente del periodo (o de ?run_id) con regla, severidad, explicación y causas; exige payroll.results.view", False),
    ("PER", 3, "post", "/payroll-run-anomalies/{id}/review", "payroll.periods.calculate", "Marcar una anomalía como revisada con nota obligatoria; 409 si ya no está abierta", False),
    ("PER", 3, "post", "/payroll-run-anomalies/{id}/dismiss", "payroll.periods.calculate", "Descartar una anomalía con nota obligatoria; 409 si ya no está abierta", False),
    ("PER", 3, "get", "/payroll-variance-thresholds", "payroll.periods.view", "Umbrales de variación por empresa y concepto (?filter[legal_entity_id])", False),
    ("PER", 3, "post", "/payroll-variance-thresholds", "payroll.periods.calculate", "Crear o reemplazar un umbral de variación (legal_entity_id, payroll_concept_id, threshold_pct)", False),
    ("PER", 3, "delete", "/payroll-variance-thresholds/{id}", "payroll.periods.calculate", "Quitar un umbral de variación (vuelve a regir el parámetro general)", False),
    # PER-9 · Planilla complementaria de un periodo cerrado o pagado (ADR 0017).
    ("PER", 3, "post", "/payroll-periods/{id}/complementary", "payroll.periods.create", "Abrir una planilla complementaria (tipo special) de un periodo cerrado o pagado, enlazada al original; 409 si el periodo no está cerrado", False),
    # PER-10 · Pago: lotes por banco, archivo por formato (ADR 0020), confirmación y estado pagado.
    ("PER", 3, "get", "/payroll-periods/{id}/payment-batches", "payroll.periods.view", "Lotes de pago del periodo; los importes solo con payroll.results.view", False),
    ("PER", 3, "post", "/payroll-periods/{id}/payment-batches", "payroll.periods.mark_paid", "Preparar los lotes de pago por banco desde la corrida cerrada (cuentas vigentes a la fecha de pago); devuelve lotes, trabajadores sin cuenta y totales cuadrados; 409 si el periodo no está cerrado o ya tiene lotes", False),
    ("PER", 3, "get", "/payroll-payment-batches/{id}", "payroll.periods.view", "Detalle de un lote de pago con sus partidas", False),
    ("PER", 3, "post", "/payroll-payment-batches/{id}/generate", "payroll.periods.mark_paid", "Generar el archivo bancario del lote en el formato indicado (format, por defecto generic_csv); 409 si una cuenta cambió", False),
    ("PER", 3, "get", "/payroll-payment-batches/{id}/file", "payroll.periods.mark_paid", "Descargar el archivo bancario generado (queda en auditoría); 409 si no se generó", False),
    ("PER", 3, "post", "/payroll-payment-batches/{id}/confirm", "payroll.periods.mark_paid", "Confirmar el pago del lote con referencia del banco y partidas rechazadas (idempotente)", False),
    ("PER", 3, "post", "/payroll-payment-batches/{id}/cancel", "payroll.periods.mark_paid", "Anular un lote no confirmado con motivo", False),
    ("BOL", 3, "get", "/me/payslips", "-", "BOL-3 · Boletas propias (historial de todas las relaciones del usuario, incluidas las de periodos migrados), sin las anuladas salvo ?include_voided=1", False),
    ("BOL", 3, "get", "/me/payslips/{id}", "-", "BOL-2 · Boleta propia con sus líneas (solo el titular; de otro, 404)", False),
    ("BOL", 3, "get", "/me/payslips/{id}/file", "-", "BOL-2 · RN-BOL-02 · PDF de la boleta propia; la primera apertura y cada descarga quedan como constancia de entrega", False),
    ("BOL", 3, "post", "/me/payslips/{id}/acknowledge", "-", "BOL-2 · RN-BOL-03 · Acuse de recibo del titular (IP y dispositivo como evidencia); 409 si ya tiene acuse o está anulada", False),
    ("BOL", 3, "get", "/me/payslips/{id}/explanation", "-", "BOL-5 · Qué cambió el neto frente a la boleta anterior y por qué, desde la traza del cálculo (solo el titular)", False),
    ("BOL", 3, "post", "/payroll-periods/{id}/payslips", "payroll.payslips.publish", "BOL-1 · Generar las boletas del periodo aprobado o cerrado desde su corrida vigente: una por relación calculada, PDF al legajo; idempotente. Una boleta de otra corrida se anula y la nueva la referencia (RN-BOL-04). Con boletas.publicar_al_cerrar se publican al generarse", False),
    ("BOL", 3, "post", "/payroll-periods/{id}/payslips/publish", "payroll.payslips.publish", "BOL-2 · Publicar en el portal todas las boletas generadas del periodo y avisar a cada trabajador", False),
    ("BOL", 3, "get", "/payroll-periods/{id}/payslip-summary", "payroll.payslips.view", "BOL-2 · Resumen de entrega del periodo: generadas, publicadas, vistas, con acuse, pendientes de acuse, en físico y anuladas", False),
    ("BOL", 3, "get", "/payslips/{id}/file", "payroll.payslips.view", "BOL-3 · PDF de la boleta (RN-BOL-06: otro distinto del titular necesita además payroll.results.view; queda en el registro de accesos)", False),
    ("BOL", 3, "get", "/payslips/{id}/explanation", "payroll.payslips.view", "BOL-5 · Explicación del cambio de neto frente a la boleta anterior (conceptos nuevos o que desaparecen, días, sueldo, quinta, descuentos) citando conceptos y montos de la traza; con payroll.results.view", False),
    ("BOL", 3, "get", "/payslips/{id}/deliveries", "payroll.payslips.view", "BOL-2 · Constancias de entrega de la boleta: emisión, publicación, primera vista, descarga, acuse y entrega en físico", False),
    ("BOL", 3, "post", "/payslips/{id}/deliver-printed", "payroll.payslips.publish", "BOL-2 · RN-BOL-07 · Registrar la entrega en físico (delivered_on, evidence_document_id del cargo escaneado en el legajo, note)", False),
    ("BOL", 3, "post", "/payslips/bulk-download", "payroll.payslips.bulk_download", "BOL-3 · RN-BOL-08 · Descarga masiva por periodo, unidad o selección (payroll_period_id?, org_unit_id?, payslip_ids?): ZIP de PDF por enlace temporal; queda registrado quién lo pidió", False),
    # BSO-2 · Depósitos de CTS del proceso de CTS (uno por trabajador con su entidad depositaria) y liquidación de depósito.
    ("BSO", 3, "get", "/payroll-periods/{id}/cts-deposits", "payroll.benefit_runs.view", "Depósitos de CTS del proceso de CTS a partir de su último cálculo (meses y días computables, entidad depositaria, estado); los importes solo con payroll.results.view; 409 si el periodo no es de CTS", False),
    ("BSO", 3, "post", "/cts-deposits/{id}/deposit", "payroll.benefit_runs.manage_cts", "Registrar el depósito (deposited_on, deposit_reference) y emitir la liquidación de depósito de CTS al legajo y al portal (RN-BSO-06); idempotente con la misma referencia", False),
    # BSO-3 · Distribución anual de utilidades por empresa y ejercicio (RN-BSO-08 a RN-BSO-10).
    ("BSO", 3, "get", "/profit-sharing-distributions", "payroll.benefit_runs.view", "Distribuciones de utilidades por empresa y ejercicio; la renta y los montos solo con payroll.results.view", False),
    ("BSO", 3, "post", "/profit-sharing-distributions", "payroll.benefit_runs.configure_profit_sharing", "Registrar la renta neta antes de impuestos declarada y la actividad de la empresa para un ejercicio (legal_entity_id, fiscal_year, net_income_before_tax, activity); 409 si ya existe", False),
    ("BSO", 3, "get", "/profit-sharing-distributions/{id}", "payroll.benefit_runs.view", "Detalle de la distribución con la liquidación de cada trabajador (parte por días y parte por remuneraciones, cesados incluidos)", False),
    ("BSO", 3, "post", "/profit-sharing-distributions/{id}/calculate", "payroll.benefit_runs.configure_profit_sharing", "Calcular o recalcular el reparto: porcentaje de la actividad, mitad por días laborados (AUS-6) y mitad por remuneraciones, tope individual; 422 profit_sharing_not_required bajo el mínimo de trabajadores", False),
    ("BSO", 3, "post", "/profit-sharing-distributions/{id}/approve", "payroll.benefit_runs.approve", "Aprobar la distribución calculada: el proceso de utilidades de planilla la toma como monto asignado", False),
    ("LIQ", 3, "post", "/settlements/simulate", "payroll.settlements.simulate", "LIQ-2 · Simular la liquidación de una relación para una o dos fechas de cese hipotéticas (employment_id, termination_dates[], severance_applies, include_pending_salary, deductions[]) sin registrar el cese ni guardar nada; deja el acceso sensible en el registro de accesos (RN-LIQ-09)", False),
    ("LIQ", 3, "post", "/settlements/{id}/submit", "payroll.settlements.calculate", "LIQ-3 · Enviar la liquidación calculada y sin errores a aprobación (con flujo WFL si está configurado)", False),
    ("LIQ", 3, "post", "/settlements/{id}/return", "payroll.settlements.approve", "LIQ-3 · Devolver la liquidación en aprobación a «calculada» con observaciones (reason)", False),
    ("LIQ", 3, "post", "/settlements/{id}/documents", "payroll.settlements.mark_paid", "LIQ-4 · Generar desde plantilla (o el formato base) la hoja de liquidación, el certificado de trabajo, la carta de liberación de CTS y la constancia de cese de la liquidación pagada; con send_for_signature los envía a firma (DOC-6)", False),
    ("LIQ", 3, "post", "/settlements/{id}/deliver-documents", "payroll.settlements.mark_paid", "LIQ-4 · Registrar la entrega de los documentos de cese firmados (delivery_method): quedan en el legajo y visibles para el ex colaborador; 409 documents_not_signed", False),
    ("DEC", 3, "post", "/declaration-files/preview", "payroll.declaration_files.create", "Validación previa y borrador de PLAME, AFPnet o T-Registro sin guardar", False),
    ("DEC", 3, "post", "/declaration-files/{id}/accept", "payroll.declaration_files.mark_submitted", "DEC-2 · DEC-4 · Registrar la respuesta aceptada (en AFPnet, liquidation con contribution, commission y premium concilia el cálculo propio con tolerancia; en T-Registro guarda lo declarado por tipo de registro)", False),
    ("DEC", 3, "post", "/declaration-files/{id}/observe", "payroll.declaration_files.mark_submitted", "DEC-2 · Registrar la respuesta observada con su observación (luego se rectifica)", False),
    ("DEC", 3, "get", "/declaration-files/{id}/files", "payroll.declaration_files.view", "DEC-2 · Archivos generados de la declaración con huella, tamaño, versión del generador, autor y fecha (los sustituidos se conservan)", False),
    ("DEC", 3, "get", "/declaration-files/{id}/files/{file_id}/file", "payroll.declaration_files.view", "DEC-2 · Descargar un archivo generado (queda en auditoría con su huella, RN-DEC-10)", False),
    ("DEC", 3, "get", "/statutory-mapping-check", "payroll.declaration_files.view", "DEC-1 · Conceptos usados en el periodo sin código de la Tabla 22 vigente a su fecha (?payroll_period_id); impiden generar la PLAME", False),
    ("DEC", 3, "get", "/payroll-concepts/{id}/statutory-mappings", "payroll.concepts.view", "DEC-1 · Historia con vigencia del código de declaración de un concepto", False),
    ("DEC", 3, "get", "/registry-events", "payroll.declaration_files.view", "DEC-3 · Pendientes de T-Registro (altas, bajas) con su plazo según los parámetros treg_*; meta.deadlines con los plazos vigentes", False),
    ("DEC", 3, "post", "/registry-events/sync", "payroll.declaration_files.create", "DEC-3 · Crear los pendientes de T-Registro que falten para una empresa desde los ingresos y ceses (idempotente)", False),
    ("DEC", 3, "get", "/registry-reconciliation", "payroll.declaration_files.view", "DEC-3 · Conciliar lo declarado en T-Registro con la historia de la relación laboral (?legal_entity_id)", False),
    ("DEC", 3, "get", "/bank-file-templates", "payroll.declaration_files.view", "DEC-5 · Plantillas de archivo bancario: las del paquete de país (por validar) y las propias", False),
    ("DEC", 3, "post", "/bank-file-templates", "payroll.file_formats.update", "DEC-5 · Crear una plantilla de archivo bancario (definition con separador o ancho fijo, cabecera, detalle, cierre y reglas de cuentas)", False),
    ("DEC", 3, "patch", "/bank-file-templates/{id}", "payroll.file_formats.update", "DEC-5 · Editar, activar o desactivar una plantilla propia (lock_version)", False),
    ("DEC", 3, "get", "/withholding-certificates", "payroll.fifth_category_ledger.view", "DEC-6 · Certificados de rentas y retenciones de quinta emitidos (filter[employment_id], filter[fiscal_year]); montos con permiso del libro", False),
    ("DEC", 3, "post", "/withholding-certificates", "payroll.declaration_files.create", "DEC-6 · Emitir el certificado de un trabajador y ejercicio (reason annual, termination u on_request) desde el libro de retenciones; 409 si no hay movimientos", False),
    ("DEC", 3, "get", "/withholding-certificates/{id}/certificate", "payroll.fifth_category_ledger.view", "DEC-6 · Descargar el PDF del certificado (queda en auditoría)", False),
    ("DEC", 3, "post", "/fifth-category/simulate", "payroll.fifth_category_ledger.view", "Simular la retención de quinta categoría de una relación y mes", False),
    ("DEC", 3, "post", "/employments/{employment_id}/registry-validation", "payroll.registry_profiles.view", "DEC-8 · Validación previa al alta en el registro laboral (TR-01 a TR-22): cada hallazgo con code, field, screen (pantalla de origen), severity (error, warning, alert) y blocking; ready, extemporaneous y days_late", False),
    ("DEC", 3, "get", "/declaration-log", "payroll.declaration_files.view", "DEC-7 · Bitácora de declaraciones por empresa y periodo (?legal_entity_id, ?from y ?to AAAAMM; por defecto los seis meses anteriores): lo esperado, lo que falta (missing) y log_status generated|submitted|paid|rectified con responsable y constancias; meta.summary por estado", False),
    ("DEC", 3, "patch", "/declaration-files/{id}", "payroll.declaration_files.mark_submitted", "DEC-7 · Asignar el responsable (responsible_user_id) o adjuntar la constancia de presentación (submission_document_id); enviar status responde 422 (el estado cambia solo por acciones)", False),
    ("DEC", 3, "post", "/declaration-files/{id}/register-payment", "payroll.declaration_files.mark_submitted", "DEC-7 · Registrar el pago de una declaración presentada: payment_reference, paid_at? y document_id? (constancia); 409 si no está presentada o ya se pagó", False),
    ("DEC", 3, "get", "/me/external-income-declarations", "-", "DEC-9 · Portal: mis declaraciones juradas de rentas de otros empleadores del ejercicio (?fiscal_year); meta.warning = no_external_income_declaration si no hay ninguna validada", False),
    ("DEC", 3, "post", "/me/external-income-declarations", "-", "DEC-9 · Portal: presentar la declaración jurada (employment_id? propio, fiscal_year, kind, employer_tax_id, employer_name, gross_income, tax_withheld, this_employer_withholds?, monthly_detail?, document_id?); nace recibida y RRHH la valida", False),
    ("DEC", 3, "post", "/platform/statutory-file-layouts", "platform.country_packs.publish", "DEC-10 · Cargar una versión nueva de una estructura de archivo oficial como datos (country, filing_kind, structure_code, name, file_name_pattern, layout_version, valid_from, source, fields[]); cierra la versión anterior y nace sin verificar (solo borradores); 409 si la versión ya existe", False),
    ("DEC", 3, "post", "/platform/statutory-file-layouts/{id}/verify", "platform.country_packs.publish", "DEC-10 · Marcar verificada una estructura contra la herramienta oficial (desde entonces genera archivos definitivos); 409 si ya lo está", False),
    ("SST", 7, "post", "/sst/elections/{id}/votes", "sst.elections.vote", "Emitir el voto en una elección del comité de SST (secreto)", False),
    ("SST", 7, "delete", "/sst/incidents/{id}", "sst.incidents.update", "Eliminar un incidente (bloqueado mientras rige su plazo de conservación, RN-SST-01)", False),
    ("SST", 7, "post", "/sst/incidents/{id}/classify", "sst.incidents.update", "Clasificar un incidente; si es mortal o peligroso abre el plazo de notificación a la autoridad (RN-SST-03)", False),
    ("SST", 7, "post", "/sst/incidents/{id}/dismiss", "sst.incidents.update", "Descartar un reporte de SST con motivo", False),
    ("SST", 7, "post", "/sst/incidents/{id}/investigate", "sst.incidents.investigate", "Iniciar la investigación de un incidente con su responsable", False),
    ("SST", 7, "patch", "/sst/incidents/{id}/investigation", "sst.incidents.investigate", "Registrar causas, método y conclusiones de la investigación", False),
    ("SST", 7, "post", "/sst/incidents/{id}/define-measures", "sst.incidents.investigate", "Definir las medidas correctivas de un incidente investigado", False),
    ("SST", 7, "post", "/sst/incidents/{id}/close", "sst.incidents.close", "Cerrar un incidente (RN-SST-02)", False),
    ("SST", 7, "post", "/sst/incidents/{id}/authority-notification", "sst.incidents.update", "Registrar la notificación a la autoridad de trabajo", False),
    ("SST", 7, "post", "/sst/incidents/{id}/files", "sst.incidents.update", "Adjuntar una foto o archivo a un incidente", False),
    ("SST", 7, "post", "/me/sst-incidents", "sst.incidents.create", "Reportar un incidente de SST desde el portal o el celular (también anónimo)", False),
    ("SST", 7, "post", "/sst/corrective-actions/{id}/start", "sst.corrective_actions.complete", "Iniciar una medida correctiva", False),
    ("SST", 7, "post", "/sst/corrective-actions/{id}/execute", "sst.corrective_actions.complete", "Marcar una medida correctiva como ejecutada (con evidencia)", False),
    ("SST", 7, "post", "/sst/corrective-actions/{id}/evidence", "sst.corrective_actions.complete", "Adjuntar la evidencia de una medida correctiva", False),
    ("SST", 7, "post", "/sst/corrective-actions/{id}/verify", "sst.corrective_actions.verify", "Verificar la eficacia de una medida correctiva", False),
    ("SST", 7, "post", "/sst/corrective-actions/{id}/reject-verification", "sst.corrective_actions.verify", "Rechazar la verificación de una medida correctiva (vuelve a ejecución)", False),
    ("SST", 7, "post", "/sst/corrective-actions/{id}/discard", "sst.corrective_actions.update", "Descartar una medida correctiva con motivo", False),
    ("SST", 7, "get", "/sst/iperc-methodology", "sst.risks.view", "Metodología IPERC vigente (índices y niveles)", False),
    ("SST", 7, "get", "/sst/risk-matrices/{id}/versions", "sst.risks.view", "Versiones de una matriz IPERC", False),
    ("SST", 7, "post", "/sst/risk-matrices/{id}/approve", "sst.risks.update", "Aprobar una matriz IPERC (reemplaza la versión aprobada anterior)", False),
    ("SST", 7, "post", "/sst/risk-matrices/{id}/new-version", "sst.risks.create", "Crear la siguiente versión de una matriz IPERC aprobada", False),
    ("SST", 7, "post", "/sst/checklist-templates/{id}/archive", "sst.inspections.update", "Archivar una lista de verificación", False),
    ("SST", 7, "post", "/sst/inspections/{id}/complete", "sst.inspections.close", "Completar una inspección con respuestas y hallazgos (idempotente por client_id)", False),
    ("SST", 7, "post", "/sst/inspections/{id}/cancel", "sst.inspections.update", "Cancelar una inspección programada", False),
    ("SST", 7, "post", "/sst/inspections/{id}/findings", "sst.inspections.update", "Agregar un hallazgo a una inspección realizada", False),
    ("SST", 7, "post", "/sst/inspection-findings/{id}/photo", "sst.inspections.update", "Adjuntar la foto de un hallazgo", False),
    ("SST", 7, "post", "/sst/inspection-findings/{id}/corrective-action", "sst.corrective_actions.create", "Generar la medida correctiva de un hallazgo", False),
    ("SST", 7, "post", "/sst/medical-exams/{id}/record", "sst.medical_exams.update", "Registrar el resultado de un examen programado", False),
    ("SST", 7, "post", "/sst/medical-exams/{id}/cancel", "sst.medical_exams.update", "Cancelar un examen programado", False),
    ("SST", 7, "post", "/sst/medical-exams/{id}/file", "sst.medical_exams.update", "Adjuntar el resultado de un examen (dato de salud)", False),
    ("SST", 7, "get", "/sst/medical-exams/{id}/file", "sst.medical_exams.view", "Descargar el resultado de un examen (queda en el registro de accesos)", False),
    ("SST", 7, "get", "/sst/medical-fitness", "sst.medical_exams.view_fitness", "Aptitud y restricciones de los exámenes (sin resultados ni detalle clínico)", False),
    ("SST", 7, "get", "/sst/medical-fitness/expiring", "sst.medical_exams.view_fitness", "Exámenes por vencer agrupados por sede (RN-SST-05)", False),
    ("SST", 7, "post", "/sst/trainings/{id}/hold", "sst.inspections.update", "Registrar la realización de una capacitación con asistencia y evaluación", False),
    ("SST", 7, "post", "/sst/trainings/{id}/cancel", "sst.inspections.update", "Cancelar una capacitación planificada", False),
    ("SST", 7, "get", "/sst/training-record", "sst.inspections.view", "Registro anual de capacitaciones de SST por trabajador", False),
    ("SST", 7, "get", "/sst/training-gaps", "sst.inspections.view", "Quién no completó una capacitación obligatoria, con su jefe", False),
    ("SST", 7, "get", "/sst/drills", "sst.inspections.view", "Listar simulacros", False),
    ("SST", 7, "post", "/sst/drills", "sst.inspections.create", "Registrar un simulacro", False),
    ("SST", 7, "get", "/sst/programs", "sst.committees.view", "Listar planes anuales de SST con su cumplimiento", False),
    ("SST", 7, "post", "/sst/programs", "sst.committees.create", "Crear el plan anual de SST de una empresa", False),
    ("SST", 7, "get", "/sst/programs/{id}", "sst.committees.view", "Ver el plan anual de SST con sus actividades", False),
    ("SST", 7, "post", "/sst/programs/{id}/approve", "sst.committees.update", "Aprobar el plan anual de SST", False),
    ("SST", 7, "post", "/sst/programs/{id}/activities", "sst.committees.update", "Agregar una actividad al plan anual", False),
    ("SST", 7, "post", "/sst/program-activities/{id}/complete", "sst.committees.update", "Marcar como cumplida una actividad del plan anual", False),
    ("SST", 7, "get", "/sst/committee-requirement", "sst.committees.view", "¿Comité o supervisor? Según la dotación y el parámetro vigente (RN-SST-07)", False),
    ("SST", 7, "post", "/sst/committees/{id}/members", "sst.committees.update", "Agregar un miembro al comité o supervisor", False),
    ("SST", 7, "post", "/sst/committee-members/{id}/declare-vacancy", "sst.committees.update", "Declarar la vacancia de un miembro con motivo", False),
    ("SST", 7, "post", "/sst/elections/{id}/candidates", "sst.elections.open_nominations", "Inscribir un candidato (un integrante de la junta no puede postular, RN-SST-15)", False),
    ("SST", 7, "get", "/me/sst-elections", "sst.elections.vote", "Elecciones del comité de SST en las que el colaborador puede votar", False),
    ("SST", 7, "get", "/sst/records", "sst.records.export", "Registros obligatorios de SST con su plazo de conservación", False),
    ("SST", 7, "get", "/sst/records/download", "sst.records.export", "Exportar un registro obligatorio de SST por periodo (CSV, completo o simplificado)", False),
    ("SST", 7, "get", "/sst/agent-monitorings", "sst.inspections.view", "Listar monitoreos de agentes", False),
    ("SST", 7, "post", "/sst/agent-monitorings", "sst.inspections.create", "Registrar un monitoreo de agentes", False),
    ("SST", 7, "get", "/sst/audits", "sst.inspections.view", "Listar auditorías del sistema de gestión de SST", False),
    ("SST", 7, "post", "/sst/audits", "sst.inspections.create", "Registrar una auditoría del sistema de gestión de SST", False),
    ("SST", 7, "get", "/sst/safety-equipment", "sst.inspections.view", "Listar equipos de seguridad o emergencia", False),
    ("SST", 7, "post", "/sst/safety-equipment", "sst.inspections.create", "Registrar un equipo de seguridad o emergencia", False),
    ("SST", 7, "get", "/sst/dashboard", "sst.incidents.view", "Tablero de SST: índices, días sin accidentes, medidas y vencimientos", False),
    # OKR-1 · Ciclos de objetivos: fechas de definición, seguimiento y cierre, frecuencia de actualización, aprobación y pesos.
    ("OKR", 4, "get", "/goal-cycles", "performance.objectives.view", "OKR-1 · Ciclos de objetivos (filter[status]) con conteo de objetivos y avance promedio", False),
    ("OKR", 4, "post", "/goal-cycles", "performance.objectives.manage_company", "OKR-1 · Crear un ciclo (name, starts_on, ends_on, definition_ends_on, checkin_frequency_days, requires_approval, uses_weights); nace en borrador", False),
    ("OKR", 4, "patch", "/goal-cycles/{id}", "performance.objectives.manage_company", "OKR-1 · Editar un ciclo que no está cerrado (fechas, frecuencia, aprobación, pesos)", False),
    ("OKR", 4, "post", "/goal-cycles/{id}/activate", "performance.objectives.manage_company", "OKR-1 · Abrir el ciclo: desde ahí se definen y siguen sus objetivos", False),
    ("OKR", 4, "post", "/goal-cycles/{id}/close", "performance.objectives.manage_company", "OKR-1 · RN-OKR-05 · Cerrar el ciclo: cierra con su avance los objetivos activos o en riesgo y ya no admite avances", False),
    ("OKR", 4, "post", "/objectives/{id}/submit", "performance.objectives.update", "ME-27 · Enviar: con resultados clave con meta y, si el ciclo usa pesos, pesos individuales que suman 100 (RN-OKR-03); sin aprobación pendiente queda activo", False),
    ("OKR", 4, "post", "/objectives/{id}/approve", "performance.objectives.activate", "ME-27 · Aprobar un objetivo en aprobación (su jefe o RRHH; nunca el dueño)", False),
    ("OKR", 4, "post", "/objectives/{id}/return", "performance.objectives.activate", "ME-27 · Devolver a borrador con comentario (reason)", False),
    ("OKR", 4, "post", "/objectives/{id}/mark-at-risk", "performance.objectives.check_in", "ME-27 · Marcar en riesgo (comment); avisa al jefe", False),
    ("OKR", 4, "post", "/objectives/{id}/change-target", "performance.objectives.update", "ME-27 · RN-OKR-04 · Modificar la meta o el peso de un objetivo aprobado (reason, weight, key_results[{id, target_value, weight}]): vuelve a aprobación y queda en el historial", False),
    ("OKR", 4, "post", "/objectives/{id}/cancel", "performance.objectives.close", "ME-27 · Cancelar con motivo (reason)", False),
    ("OKR", 4, "post", "/objectives/{id}/key-results", "performance.objectives.update", "OKR-2 · Agregar un resultado clave (title, metric_kind, start_value, target_value, unit, weight, milestones) a un objetivo en borrador", False),
    ("OKR", 4, "patch", "/objectives/{id}/key-results/{key_result_id}", "performance.objectives.update", "OKR-2 · Editar un resultado clave de un objetivo en borrador (la meta de uno aprobado se cambia con change-target)", False),
    ("OKR", 4, "get", "/objectives/{id}/check-ins", "performance.objectives.view", "OKR-2 · Historial de actualizaciones del objetivo (valor, avance, confianza, comentario, evidencia y autor)", False),
    ("OKR", 4, "post", "/objectives/{id}/check-ins", "performance.objectives.check_in", "OKR-2 · OKR-4 · Registrar avance de un resultado clave (key_result_id, value o milestones, confidence, comment, evidence_url o evidence_document_id); recalcula el avance (RN-OKR-01, RN-OKR-02); 409 con el ciclo cerrado (RN-OKR-05)", False),
    ("OKR", 4, "get", "/objectives-tree", "performance.objectives.view", "OKR-3 · Árbol de alineación del ciclo (cycle_id): objetivos corporativos con lo que aporta cada nivel; meta.unaligned lista los de unidad o individuales sin objetivo superior", False),
    ("OKR", 4, "get", "/objectives-dashboard", "performance.objectives.view", "OKR-4 · Tablero por unidad (cycle_id, org_unit_id): objetivos, avance promedio, en riesgo y sin actualizar (RN-OKR-06)", False),
    ("OKR", 4, "get", "/me/objectives", "performance.objectives.view", "OKR-4 · Mis objetivos de los ciclos abiertos con su avance y si están sin actualizar", False),
    ("CMP", 4, "post", "/competencies/{id}/restore", "performance.competencies.archive", "CMP-1 · Restaurar una competencia archivada", False),
    ("CMP", 4, "get", "/job-profiles/{id}/competency-profile", "performance.competencies.view", "CMP-2 · Perfil de competencias vigente del puesto: competencias, nivel esperado y peso, con su versión", False),
    ("CMP", 4, "put", "/job-profiles/{id}/competency-profile", "performance.competencies.update", "CMP-2 · Reemplazar el perfil de competencias del puesto (requirements[{competency_id, required_level, weight}], effective_on, change_reason): guarda una versión nueva", False),
    ("CMP", 4, "get", "/job-profiles/{id}/competency-profile/versions", "performance.competencies.view", "CMP-2 · Versiones del perfil de competencias del puesto", False),
    ("CMP", 4, "get", "/competency-profile-coverage", "performance.competencies.view", "CMP-2 · Reporte de puestos activos con y sin perfil de competencias (filter[missing]=1 para solo los que no tienen)", False),
    ("CMP", 4, "post", "/skills/{id}/restore", "performance.skills.archive", "CMP-3 · Restaurar una habilidad archivada", False),
    ("CMP", 4, "get", "/me/skills", "performance.skills.view", "CMP-3 · Mis habilidades y certificaciones con su estado (declarada, validada, rechazada, vencida o por revalidar)", False),
    ("CMP", 4, "post", "/me/skills", "performance.skills.declare", "CMP-3 · RN-CMP-04 · Declarar una habilidad propia (skill_id, declared_level, expires_on, certificate_number, issuer, evidence_note): queda declarada hasta que el jefe la valide", False),
    ("CMP", 4, "patch", "/me/skills/{id}", "performance.skills.declare", "CMP-3 · Actualizar una habilidad propia (nivel, vencimiento, evidencia): vuelve a quedar declarada", False),
    ("CMP", 4, "get", "/employments/{employment_id}/skills", "performance.skills.view", "CMP-3 · Habilidades y certificaciones de un colaborador de su alcance", False),
    ("CMP", 4, "post", "/employment-skills/{id}/validate", "performance.skills.validate", "CMP-3 · RN-CMP-04 · Validar una habilidad declarada de alguien de su equipo (level, comment); fija la fecha de revalidación (RN-CMP-06)", False),
    ("CMP", 4, "post", "/employment-skills/{id}/reject", "performance.skills.validate", "CMP-3 · Rechazar una habilidad declarada con comentario", False),
    ("CMP", 4, "get", "/skill-matrix", "performance.skills.view", "CMP-3 · Matriz personas × habilidades de su alcance (org_unit_id, skill_id, min_level, status): también responde quién tiene una habilidad y con qué nivel", False),
    ("CMP", 4, "get", "/skill-alerts", "performance.skills.view", "CMP-3 · Certificaciones vencidas o por vencer (habilidades.aviso_vencimiento_dias) y validaciones por revalidar de su alcance", False),
    ("CMP", 4, "post", "/employments/{employment_id}/competency-levels", "performance.skills.validate", "CMP-4 · RN-CMP-02 · Registrar el nivel observado de una competencia (competency_id, level, assessed_on, source manager o assessment, comment) de alguien de su alcance; guarda fuente, fecha, autor y escala", False),
    ("CMP", 4, "get", "/employments/{employment_id}/competency-gaps", "performance.competencies.view_levels", "CMP-4 · RN-CMP-03 · Nivel actual frente al requerido por su puesto, por competencia; sin nivel actual se muestra «sin evaluar», no cero", False),
    ("CMP", 4, "get", "/competency-gaps", "performance.competencies.view_levels", "CMP-4 · Brechas agregadas por equipo o unidad (org_unit_id): personas por debajo del nivel requerido y brecha promedio por competencia", False),
    ("CAR", 5, "post", "/development-plans/{id}/cancel", "careers.development_plans.update", "CAR-1 · Cancelar un plan en borrador o activo (reason)", False),
    ("CAR", 5, "post", "/development-plans/{id}/actions", "careers.development_plans.update", "CAR-1 · CAR-3 · Agregar una acción (competency_id o skill_id, current_level, target_level, action_kind, description, course_id, mentor_employment_id, owner_employment_id, starts_on, due_on, source); una acción de curso crea su inscripción (RN-CAR-04); 409 si el plan está cerrado", False),
    ("CAR", 5, "patch", "/development-plans/{id}/actions/{action_id}", "careers.development_plans.update", "CAR-1 · Editar una acción abierta (descripción, responsable, fechas, niveles, notas de seguimiento)", False),
    ("CAR", 5, "post", "/development-plans/{id}/actions/{action_id}/progress", "careers.development_plans.update", "CAR-1 · Registrar el avance de una acción (progress_pct 0 a 100, follow_up_notes): 100 la da por cumplida y recalcula el avance del plan", False),
    ("CAR", 5, "post", "/development-plans/{id}/actions/{action_id}/drop", "careers.development_plans.update", "CAR-1 · Descartar una acción con motivo (reason); deja de contar en el avance", False),
    ("CAR", 5, "get", "/employments/{employment_id}/development-gaps", "careers.development_plans.view", "CAR-1 · Brechas de la persona frente al perfil de su puesto actual (nivel vigente y requerido por competencia) para armar el plan; sin nivel registrado figura «sin evaluar»", False),
    ("CAR", 5, "get", "/me/development-plans", "careers.development_plans.view", "CAR-1 · Mis planes de desarrollo con sus acciones y su avance", False),
    ("CAR", 5, "post", "/me/development-plans/{id}/agree", "careers.development_plans.view", "CAR-1 · Dar mi conformidad a un plan en borrador (comment); sin ella el jefe no puede activarlo", False),
    ("CAR", 5, "post", "/me/development-plan-actions/{id}/progress", "careers.development_plans.view", "CAR-1 · Registrar el avance de una acción de mi plan activo (progress_pct, follow_up_notes)", False),
    ("CAR", 5, "post", "/career-paths/{id}/restore", "careers.paths.archive", "CAR-2 · Restaurar una ruta archivada", False),
    ("CAR", 5, "get", "/me/career-paths", "careers.paths.view", "CAR-2 · Rutas posibles desde mi puesto actual: siguientes pasos (incluidos los laterales) con requisitos y meses típicos", False),
    ("CAR", 5, "get", "/employments/{employment_id}/career-gaps", "careers.paths.view", "CAR-3 · RN-CAR-03 · Competencias requeridas por el puesto destino (target_job_profile_id) frente al nivel actual de la persona, con brecha y acciones sugeridas; informa requisitos, no promete promociones", False),
    ("CAR", 5, "post", "/succession-plans/{id}/candidates", "careers.succession_plans.update", "CAR-4 · Proponer un sucesor (employment_id, readiness, rank, notes, development_plan_id); un mismo sucesor puede estar en varias posiciones; 409 si ya figura", False),
    ("CAR", 5, "patch", "/succession-plans/{id}/candidates/{candidate_id}", "careers.succession_plans.update", "CAR-4 · Reevaluar un sucesor de forma individual (readiness, rank, notes, development_plan_id)", False),
    ("CAR", 5, "post", "/succession-plans/{id}/candidates/{candidate_id}/remove", "careers.succession_plans.update", "CAR-4 · Retirar a un sucesor con motivo (reason); queda en el historial", False),
    ("CAR", 5, "post", "/succession-plans/{id}/candidates/{candidate_id}/disclose", "careers.succession_plans.update", "CAR-4 · RN-CAR-02 · RRHH decide comunicar al sucesor su condición: desde ahí la ve en su portal", False),
    ("CAR", 5, "post", "/succession-plans/{id}/mark-reviewed", "careers.succession_plans.update", "CAR-4 · RN-CAR-09 · Dar por revisado un plan marcado «por revisar» (comment): vuelve a activo", False),
    ("CAR", 5, "get", "/succession-matrix", "careers.succession_plans.view", "CAR-5 · RN-CAR-05 · Matriz de sucesión por unidad (org_unit_id, incluye subunidades): cobertura por preparación de cada posición crítica; las que no tienen sucesor preparado ahora se resaltan como riesgo", False),
    ("CAR", 5, "get", "/me/succession-nominations", "careers.development_plans.view", "CAR-4 · RN-CAR-02 · Posiciones para las que RRHH me comunicó que soy sucesor", False),
    ("CAR", 5, "get", "/potential-questionnaires", "careers.talent_reviews.view", "CAR-6 · Cuestionarios de potencial (criterios con peso y cortes bajo/alto)", False),
    ("CAR", 5, "post", "/potential-questionnaires", "careers.talent_reviews.create", "CAR-6 · Crear un cuestionario de potencial (name, description, criteria[{key, label, weight}], scale_max, low_cutoff, high_cutoff)", False),
    ("CAR", 5, "patch", "/potential-questionnaires/{id}", "careers.talent_reviews.update", "CAR-6 · Editar un cuestionario activo que aún no se usó en una valoración (409 si ya se usó)", False),
    ("CAR", 5, "post", "/potential-questionnaires/{id}/archive", "careers.talent_reviews.update", "CAR-6 · Archivar un cuestionario de potencial", False),
    ("CAR", 5, "post", "/talent-reviews/{id}/start", "careers.talent_reviews.update", "CAR-7 · Iniciar la sesión (borrador → en sesión)", False),
    ("CAR", 5, "get", "/talent-reviews/{id}/nine-box", "careers.talent_reviews.view", "CAR-6 · RN-CAR-01 · Matriz 9-box de la sesión (org_unit_id para analizar por unidad): personas por celda con quién las valoró y con qué criterios, «sin datos» de desempeño aparte y distribución; es insumo de análisis, no una decisión. Cerrada, devuelve la foto", False),
    ("CAR", 5, "post", "/talent-reviews/{id}/placements", "careers.talent_reviews.update", "CAR-6 · RN-CAR-08 · Ubicar o reubicar a una persona (employment_id, potential_answers o potential_score con criterio, performance_override y override_reason, notes): el desempeño sale de su última evaluación publicada; cada cambio queda en el historial con autor y sustento; no cambia nada de la persona", False),
    ("CAR", 5, "get", "/talent-reviews/{id}/placements/{employment_id}/history", "careers.talent_reviews.view", "CAR-6 · RN-CAR-08 · Historial de ubicaciones de una persona en la sesión con autor, criterios y sustento", False),
    ("CAR", 5, "post", "/talent-reviews/{id}/agreements", "careers.talent_reviews.update", "CAR-7 · Registrar un acuerdo de la sesión (description, owner_user_id, employment_id, due_on): crea una tarea con responsable y seguimiento", False),
    ("COM", 5, "get", "/pay-equity/report", "compensation.pay_equity.view", "COM-8 · Brecha salarial por categoría y sexo calculada al día (legal_entity_id, as_of), sin guardar; grupos pequeños agregados (RN-COM-10)", False),
    ("COM", 5, "get", "/employments/{employment_id}/total-compensation", "people.compensations.view", "COM-1 · Compensación total a una fecha (as_of): sueldo base y conceptos fijos vigentes, pagado en los últimos 12 meses según los conceptos de planilla cerrados, e historia con el cambio de cada registro; lee la fuente única (C-11), no guarda copia", False),
    ("COM", 5, "get", "/me/total-compensation", None, "COM-1 · Mi compensación total con historia, solo si la organización lo permite (compensaciones.colaborador_ve_compensacion_total)", False),
    ("COM", 5, "get", "/salary-bands/{id}/history", "compensation.bands.view", "COM-2 · Versiones de una banda (misma band_key) con su vigencia y motivo", False),
    ("COM", 5, "post", "/salary-bands/{id}/archive", "compensation.bands.update", "COM-2 · Cerrar la vigencia de una banda desde una fecha (last_day, reason); la historia se conserva", False),
    ("COM", 5, "get", "/employments/{employment_id}/band-position", "compensation.bands.view", "COM-3 · RN-COM-12 · Banda vigente del puesto y posición del sueldo (por debajo, dentro, por encima), compa-ratio y penetración, convertidos a la moneda de la banda con el tipo de cambio de la fecha; los montos solo con permiso de sueldos", False),
    ("COM", 5, "get", "/band-outliers", "compensation.bands.view", "COM-3 · Colaboradores por debajo del mínimo o por encima del máximo de su banda, filtrables por unidad (org_unit_id) y fecha", False),
    ("COM", 5, "put", "/compensation-cycles/{id}/budgets", "compensation.cycles.update", "COM-5 · Presupuesto de la campaña por unidad (org_unit_id, budget, manager_user_id) antes de lanzar", False),
    ("COM", 5, "get", "/compensation-cycles/{id}/budget-status", "compensation.cycles.view", "COM-5 · Consumo del presupuesto por unidad y total: asignado, propuesto, disponible y propuestas que lo exceden", False),
    ("COM", 5, "get", "/compensation-cycles/{id}/team", "compensation.proposals.view", "COM-4 · Equipo del jefe en la campaña: sueldo actual, banda, desempeño, lineamiento de referencia, propuesta y presupuesto restante", False),
    ("COM", 5, "post", "/compensation-cycles/{id}/launch", "compensation.cycles.open", "COM-4 · ME-29 · Lanzar: congela la población y abre las propuestas de los jefes", False),
    ("COM", 5, "post", "/compensation-cycles/{id}/close-proposals", "compensation.cycles.submit", "COM-4 · ME-29 · Cerrar propuestas y pasar a revisión de RRHH", False),
    ("COM", 5, "post", "/compensation-cycles/{id}/send-to-finance", "compensation.proposals.approve", "COM-4 · ME-29 · RRHH envía a aprobación de finanzas (todas las propuestas decididas; excepciones justificadas)", False),
    ("COM", 5, "post", "/compensation-cycles/{id}/approve", "compensation.cycles.approve", "COM-4 · ME-29 · Aprobar la etapa en curso (finanzas o dirección); dirección confirma las propuestas fuera de banda", False),
    ("COM", 5, "post", "/compensation-cycles/{id}/return", "compensation.cycles.approve", "COM-4 · ME-29 · Devolver a propuestas con observaciones (reason)", False),
    ("COM", 5, "post", "/compensation-cycles/{id}/apply", "compensation.cycles.apply", "COM-6 · RN-COM-01 · Aplicar los aumentos aprobados: cada uno crea un registro de compensación con vigencia (cierra el vigente e inserta otro), con la campaña como motivo", False),
    ("COM", 5, "post", "/compensation-cycles/{id}/cancel", "compensation.cycles.close", "COM-4 · ME-29 · Cancelar la campaña con motivo; sin efectos en sueldos", False),
    ("COM", 5, "get", "/compensation-proposals/{id}/events", "compensation.proposals.view", "COM-4 · Comentarios y decisiones de cada etapa sobre la propuesta", False),
    ("COM", 5, "post", "/compensation-proposals/{id}/comments", "compensation.proposals.view", "COM-4 · Comentar una propuesta en la etapa en curso (solo inserción)", False),
    ("COM", 5, "get", "/pay-equity/category-chart", "compensation.pay_equity.view", "COM-7 · RN-COM-07 · Cuadro de categorías y funciones: categorías con sus puestos, funciones, responsabilidad y requisitos, e incumplimientos (puestos sin categoría)", False),
    ("COM", 5, "get", "/salary-policies", "compensation.pay_equity.view", "COM-7 · Políticas salariales por razón social con su versión y estado", False),
    ("COM", 5, "post", "/salary-policies", "compensation.pay_equity.create", "COM-7 · Registrar una política salarial en borrador (legal_entity_id, title, criteria, valid_from, document_id)", False),
    ("COM", 5, "patch", "/salary-policies/{id}", "compensation.pay_equity.update", "COM-7 · Editar una política salarial en borrador", False),
    ("COM", 5, "post", "/salary-policies/{id}/publish", "compensation.pay_equity.update", "COM-7 · RN-COM-08 · Publicar la política: reemplaza la vigente y se comunica a todos los colaboradores activos para su acuse", False),
    ("COM", 5, "get", "/salary-policy-communications", "compensation.pay_equity.view", "COM-7 · Evidencia de comunicación de la política salarial (ingreso, cambio de puesto o de remuneración, actualización) con su acuse", False),
    ("COM", 5, "get", "/me/salary-policy-communications", None, "COM-7 · Mis comunicaciones de la política salarial pendientes y acusadas", False),
    ("COM", 5, "post", "/me/salary-policy-communications/{id}/acknowledge", None, "COM-7 · RN-COM-08 · Acusar recibo de la política salarial con firma electrónica simple (full_name); queda la evidencia", False),
    ("COM", 5, "get", "/pay-equity-reports", "compensation.pay_equity.view", "COM-8 · Reportes de brecha salarial guardados por fecha de corte", False),
    ("COM", 5, "post", "/pay-equity-reports", "compensation.pay_equity.create", "COM-8 · Generar y guardar el reporte de brecha de una razón social a una fecha de corte (legal_entity_id, reference_date)", False),
    ("COM", 5, "get", "/pay-equity-reports/{id}", "compensation.pay_equity.view", "COM-8 · Reporte de brecha con sus líneas por categoría, grupos agregados y comparación con el corte anterior", False),
    ("COM", 5, "patch", "/pay-equity-report-lines/{id}", "compensation.pay_equity.update", "COM-8 · RN-COM-09 · Registrar la justificación con criterios objetivos o el plan de corrección de una línea", False),
    ("COM", 5, "post", "/pay-equity-reports/{id}/finalize", "compensation.pay_equity.update", "COM-8 · Cerrar el reporte: exige justificación o plan en las líneas que superan el umbral", False),
    ("ENC", 6, "post", "/surveys/{id}/schedule", "engagement.surveys.update", "ENC-3 · Programar la encuesta para que se abra sola en opens_at (ME-30 programar). Fija preguntas, población y anonimato", False),
    ("ENC", 6, "post", "/surveys/{id}/publish", "engagement.surveys.update", "Publicar los resultados a los jefes en su alcance (ME-30). RN-ENC-09: con participación bajo el mínimo exige confirm_low_participation y una nota", False),
    ("ENC", 6, "post", "/surveys/{id}/archive", "engagement.surveys.update", "Archivar la encuesta; se conservan sus agregados (ME-30)", False),
    ("ENC", 6, "post", "/surveys/{id}/new-version", "engagement.surveys.update", "ENC-1 · Una encuesta lanzada no cambia sus preguntas: crea una versión nueva en borrador con las mismas preguntas, población y configuración", False),
    ("ENC", 6, "get", "/surveys/{id}/preview", "engagement.surveys.view", "ENC-1 · Vista previa de la encuesta como la verá el colaborador en el móvil (idioma con ?language=)", False),
    ("ENC", 6, "get", "/survey-templates", "engagement.surveys.view", "ENC-2 · Plantillas de fábrica (clima, compromiso, onboarding, salida, pulso, eNPS) y las guardadas por la organización, con sus dimensiones y preguntas sugeridas", False),
    ("ENC", 6, "post", "/survey-templates", "engagement.surveys.create", "ENC-2 · Guardar una plantilla propia (desde una encuesta con survey_id o con sus preguntas)", False),
    ("ENC", 6, "get", "/surveys/{id}/participation", "engagement.surveys.view", "ENC-3 · Participación total y por segmento; en encuestas anónimas no identifica quién respondió y agrupa los segmentos chicos", False),
    ("ENC", 6, "post", "/surveys/{id}/remind", "engagement.surveys.launch", "ENC-3 · Recordar ahora la encuesta abierta a los invitados que aún no responden", False),
    ("ENC", 6, "get", "/surveys/{id}/access-codes", "engagement.surveys.launch", "ENC-3 · Códigos de acceso para responder por enlace o en un kiosko (personal sin usuario o sin correo)", False),
    ("ENC", 6, "get", "/surveys/{id}/results", "engagement.surveys.results", "ENC-4 · ENC-6 · Resultados por dimensión y pregunta con el umbral mínimo por segmento, comparación con la medición anterior y filtros de empresa, sede y unidad", False),
    ("ENC", 6, "get", "/surveys/{id}/heatmap", "engagement.surveys.results", "ENC-6 · Mapa de calor por unidad y dimensión frente al promedio de la organización; cada celda respeta el umbral", False),
    ("ENC", 6, "get", "/surveys/{id}/comments", "engagement.surveys.comments.view", "ENC-4 · RN-ENC-08 · Comentarios abiertos agrupados al nivel que cumple el umbral, sin orden de envío", False),
    ("ENC", 6, "get", "/surveys/{id}/enps", "engagement.surveys.results", "ENC-5 · eNPS de la encuesta (promotores, pasivos, detractores y número de respuestas) y por segmento con el umbral", False),
    ("ENC", 6, "get", "/enps-trend", "engagement.surveys.results", "ENC-5 · Tendencia del eNPS entre mediciones sucesivas", False),
    ("ENC", 6, "get", "/me/surveys", "engagement.surveys.respond", "ENC-3 · Encuestas abiertas a las que fui invitado y si ya respondí", False),
    ("ENC", 6, "get", "/me/surveys/{id}", "engagement.surveys.respond", "ENC-3 · Formulario de una encuesta a la que fui invitado, con aviso de anonimato", False),
    ("ENC", 6, "post", "/surveys/{id}/responses", "engagement.surveys.respond", "ENC-3 · ENC-4 · Responder una encuesta una sola vez (si es anónima no se guarda el vínculo con la persona)", False),
    ("ENC", 6, "get", "/public/surveys/{code}", "public", "ENC-3 · Encuesta por código de acceso (enlace o kiosko) para personal sin usuario; la organización se resuelve por el host", True),
    ("ENC", 6, "post", "/public/surveys/{code}/responses", "public", "ENC-3 · Responder por código de acceso; el código sirve una sola vez", True),
    ("ENC", 6, "post", "/action-plans/{id}/activate", "engagement.action_plans.update", "ENC-7 · Activar el plan de acción", False),
    ("ENC", 6, "post", "/action-plans/{id}/cancel", "engagement.action_plans.update", "ENC-7 · Cancelar el plan de acción con motivo", False),
    ("ENC", 6, "post", "/action-plans/{id}/items", "engagement.action_plans.update", "ENC-7 · Agregar una acción con responsable y fecha; crea su tarea en la bandeja", False),
    ("ENC", 6, "patch", "/action-plans/{id}/items/{item_id}", "engagement.action_plans.update", "ENC-7 · Registrar el avance de una acción (en curso, hecha o descartada, con nota)", False),
    ("ENC", 6, "get", "/action-plans-dashboard", "engagement.action_plans.view", "ENC-7 · Avance de los planes por unidad y su comparación con la medición siguiente", False),
    # DEN-1 · DEN-2 · DEN-3 · Canal público sin sesión: la organización sale del host. El código y la clave viajan en el cuerpo
    # (nunca en la URL, que quedaría en bitácoras de acceso); sin IP, usuario ni hora (RN-DEN-01 · RN-DEN-02).
    ("DEN", 7, "get", "/public/grievance-channels/{slug}", None, "DEN-1 · Formulario del canal de denuncias: nombre, texto de presentación, categorías y si admite anónimas", True),
    ("DEN", 7, "post", "/public/grievance-channels/{slug}/complaints", None, "DEN-1 · DEN-2 · Registrar una denuncia identificada o anónima (multipart: category, description, involved_people, incident_period, location, password, reporter_name, reporter_contact, consent_to_disclose, files[]). Devuelve el código de seguimiento una sola vez; los adjuntos se limpian de metadatos y se rechaza el formato que no se puede limpiar", True),
    ("DEN", 7, "post", "/public/grievance-channels/{slug}/track", None, "DEN-3 · Consultar el estado, los mensajes y el resultado con código y clave; datos inválidos responden 422 sin revelar si el código existe", True),
    ("DEN", 7, "post", "/public/grievance-channels/{slug}/messages", None, "DEN-3 · Responder al investigador o agregar evidencia con código y clave (multipart: code, password, body, files[])", True),
    # DEN-1 · DEN-5 · RN-DEN-12 · Canales, receptores y denuncias recibidas por un tercero.
    ("DEN", 7, "get", "/complaint-channels", "grievances.settings.update", "DEN-1 · Canales de denuncia con su enlace público, categorías y receptores", False),
    ("DEN", 7, "post", "/complaint-channels", "grievances.settings.update", "DEN-1 · Crear un canal de denuncias (nombre, enlace, categorías, anónimas, receptores)", False),
    ("DEN", 7, "patch", "/complaint-channels/{id}", "grievances.settings.update", "DEN-1 · Editar un canal de denuncias: textos, categorías, receptores, activo", False),
    ("DEN", 7, "post", "/complaint-channels/{id}/complaints", "grievances.cases.admit", "DEN-1 · RN-DEN-12 · Registrar una denuncia recibida por un tercero (mesa de ayuda, jefe) con consentimiento; devuelve el código para entregarlo al denunciante", False),
    # DEN-4 · DEN-5 · Gestión del caso solo por receptores e investigadores asignados no involucrados (RN-DEN-03 · RN-DEN-04).
    ("DEN", 7, "post", "/grievances/{id}/involved-people", "grievances.cases.investigate", "DEN-5 · RN-DEN-04 · Registrar a una persona mencionada (denunciado, testigo, afectado): queda excluida del caso", False),
    ("DEN", 7, "post", "/grievances/{id}/proceedings", "grievances.cases.investigate", "DEN-4 · Registrar una actuación en la bitácora del caso (entrevista, evidencia, nota) con evidencia opcional (multipart: kind, detail, occurred_on, file)", False),
    ("DEN", 7, "get", "/grievances/{id}/messages", "grievances.cases.view", "DEN-3 · Mensajes con el denunciante", False),
    ("DEN", 7, "post", "/grievances/{id}/messages", "grievances.cases.investigate", "DEN-3 · Enviar una pregunta o comunicación al denunciante; la lee con su código", False),
    ("DEN", 7, "get", "/grievances/{id}/attachments/{attachment_id}", "grievances.cases.view", "DEN-4 · Descargar una evidencia del caso (sin metadatos)", False),
    ("DEN", 7, "post", "/grievances/{id}/protection-measures/{measure_id}/implement", "grievances.cases.add_protection_measure", "DEN-6 · RN-DEN-06 · Registrar la ejecución de una medida de protección con su fecha", False),
    ("DEN", 7, "get", "/grievances/{id}/ledger", "grievances.cases.view", "DEN-8 · RN-DEN-14 · Asientos del libro inalterable del caso con verificación de la cadena; la lectura queda registrada", False),
    ("DEN", 7, "get", "/grievances/{id}/authority-communications/{communication_id}/document", "grievances.cases.view", "DEN-8 · Comunicación a la autoridad de trabajo en PDF, sin identidad del denunciante", False),
    ("DEN", 7, "post", "/grievances/{id}/authority-communications/{communication_id}/register", "grievances.cases.investigate", "DEN-8 · Dar por presentada una comunicación a la autoridad con su cargo (multipart: file, sent_on, channel, receipt_reference)", False),
    ("DEN", 7, "get", "/grievance-statistics", "grievances.statistics.view", "DEN-4 · RN-DEN-11 · Estadísticas agregadas por categoría, estado y año; las categorías con pocos casos se agrupan", False),
    # DEN-7 · Comité o delegado según la dotación y capacitación de prevención.
    ("DEN", 7, "get", "/harassment-committees/requirement", "grievances.harassment_committees.view", "DEN-7 · RN-DEN-08 · Si corresponde comité o delegado por empresa según el parámetro vigente y si el vigente cumple", False),
    ("DEN", 7, "get", "/harassment-prevention-training", "grievances.harassment_committees.view", "DEN-7 · RN-DEN-17 · Quién no tiene al día la capacitación de prevención del hostigamiento (al ingreso y anual)", False),
    # DIS-1 · DIS-2 · DIS-3 · DIS-4 · Tipos de falta, reporte del jefe, descargos propios e historial.
    ("DIS", 7, "get", "/disciplinary-fault-types", "discipline.cases.view", "DIS-1 · Tipos de falta según el reglamento interno, con gravedad y plazo de descargos", False),
    ("DIS", 7, "post", "/disciplinary-fault-types", "discipline.cases.update", "DIS-1 · Crear un tipo de falta vinculado a la norma interna", False),
    ("DIS", 7, "patch", "/disciplinary-fault-types/{id}", "discipline.cases.update", "DIS-1 · Editar o desactivar un tipo de falta", False),
    ("DIS", 7, "post", "/disciplinary-cases/{id}/archive", "discipline.cases.update", "DIS-3 · Archivar el caso sin medida, con motivo (en evaluación exige discipline.cases.resolve)", False),
    ("DIS", 7, "post", "/disciplinary-cases/{id}/notify-measure", "discipline.cases.notify", "DIS-3 · RN-DIS-05 · RN-DIS-06 · Notificar la medida decidida: genera su documento y sus efectos (ausencia sin goce, salida)", False),
    ("DIS", 7, "get", "/disciplinary-reports", "discipline.cases.report", "DIS-1 · RN-DIS-04 · Hechos que reportó el jefe y, si se comunicó, la medida", False),
    ("DIS", 7, "post", "/disciplinary-reports", "discipline.cases.report", "DIS-1 · Reportar a RRHH un hecho de alguien de su equipo; abre el caso", False),
    ("DIS", 7, "get", "/me/disciplinary-cases", "discipline.cases.submit_defense", "DIS-2 · Imputaciones propias notificadas, con su plazo de descargos", False),
    ("DIS", 7, "post", "/me/disciplinary-cases/{id}/defense", "discipline.cases.submit_defense", "DIS-2 · Presentar descargos dentro del plazo (multipart: statement, file)", False),
    ("DIS", 7, "get", "/employments/{employment_id}/disciplinary-history", "discipline.cases.view", "DIS-4 · RN-DIS-07 · Historial disciplinario con reincidencias y sanciones vigentes o históricas", False),
    ("CUM", 7, "get", "/compliance/board", "compliance.obligations.view", "Tablero de cumplimiento con semáforo por empresa", False),
    ("CUM", 7, "post", "/compliance/ledger/verify", "compliance.ledger.verify", "Verificar la integridad de una cadena del libro de cumplimiento", False),
    ("CUM", 7, "post", "/compliance/mailbox-checks", "compliance.notices.update", "Registrar la revisión diaria de la casilla electrónica", False),
    ("CUM", 7, "get", "/compliance/mailbox-checks", "compliance.notices.view", "CUM-7 · Última revisión registrada de la casilla electrónica por empresa (RN-CUM-16)", False),
    ("CUM", 7, "post", "/compliance/sunafil-notices/{id}/prepare", "compliance.notices.update", "CUM-7 · ME-45 · Pasa el requerimiento a «en preparación»", False),
    ("CUM", 7, "get", "/compliance/obligation-templates", "compliance.obligations.view", "CUM-1 · Catálogo de obligaciones laborales del país con base legal, frecuencia y regla de aplicabilidad", False),
    ("CUM", 7, "post", "/compliance/evaluations", "compliance.obligations.reevaluate", "CUM-1 · CUM-2 · Reevalúa las obligaciones de una empresa (o de todas las del alcance) con los datos y parámetros vigentes", False),
    ("CUM", 7, "get", "/compliance/indicators", "compliance.obligations.view", "CUM-5 · Indicadores de cumplimiento (cuota de discapacidad, mujeres en edad fértil) con su explicación", False),
    ("CUM", 7, "get", "/legal-entities/{id}/insurance-gaps", "compliance.obligations.view", "CUM-4 · Trabajadores sin Vida Ley o sin SCTR (salud y pensión) y pólizas por vencer de una empresa", False),
    ("CUM", 7, "get", "/compliance/inspection-files/{id}/download-link", "compliance.inspection_files.view", "CUM-6 · Enlace temporal del paquete del expediente (índice, piezas y huellas)", False),
    ("CUM", 7, "get", "/compliance/evidence-exports/{id}/download-link", "compliance.evidence_exports.view", "CUM-8 · Enlace temporal del paquete de evidencia (manifiesto, verificador y sello)", False),
    ("SIN", 7, "get", "/unions/{id}/leave-balances", "unions.unions.manage_leaves", "SIN-3 · Cupo de licencia sindical por dirigente y año (parámetro legal mejorado por convenio)", False),
    ("SIN", 7, "get", "/unions/{id}/dues-report", "unions.memberships.view", "SIN-2 · Relación de aportes sindicales de un periodo (cuota descontada por trabajador)", False),
    ("PRI", 7, "post", "/privacy/people/{person_id}/anonymize", "privacy.people.anonymize", "Anonimizar a una persona según la política de retención", False),
    ("PRI", 7, "get", "/privacy/purposes", "privacy.processing_register.view", "PRI-1 · PRI-3 · Finalidades de tratamiento con su base legal y banco de datos", False),
    ("PRI", 7, "post", "/privacy/purposes", "privacy.processing_register.update", "PRI-3 · Registrar una finalidad de tratamiento", False),
    ("PRI", 7, "patch", "/privacy/purposes/{id}", "privacy.processing_register.update", "PRI-3 · Editar una finalidad de tratamiento", False),
    ("PRI", 7, "get", "/privacy/consent-texts", "privacy.consents.view", "PRI-1 · Textos de consentimiento por finalidad y versión", False),
    ("PRI", 7, "post", "/privacy/consent-texts", "privacy.consents.configure", "PRI-1 · Redactar una versión nueva del texto de consentimiento (borrador)", False),
    ("PRI", 7, "patch", "/privacy/consent-texts/{id}", "privacy.consents.configure", "PRI-1 · Editar un borrador de texto de consentimiento (publicado no cambia: 409)", False),
    ("PRI", 7, "post", "/privacy/consent-texts/{id}/publish", "privacy.consents.configure", "PRI-1 · Publicar el texto: los consentimientos nuevos se dan sobre esta versión", False),
    ("PRI", 7, "post", "/privacy/consents", "privacy.consents.configure", "PRI-1 · Registrar un consentimiento dado en papel o en otro canal", False),
    ("PRI", 7, "post", "/privacy/consents/{id}/revoke", "privacy.consents.configure", "PRI-1 · Revocar un consentimiento a pedido del titular; el tratamiento asociado se detiene", False),
    ("PRI", 7, "get", "/me/privacy/consents", "privacy.consents.view", "PRI-1 · Mis consentimientos y las finalidades que piden consentimiento", False),
    ("PRI", 7, "post", "/me/privacy/consents", "privacy.consents.create", "PRI-1 · Dar mi consentimiento a una finalidad (texto publicado vigente)", False),
    ("PRI", 7, "post", "/me/privacy/consents/{id}/revoke", "privacy.consents.revoke", "PRI-1 · Revocar mi consentimiento", False),
    ("PRI", 7, "post", "/privacy/subject-requests/{id}/verify-identity", "privacy.subject_requests.update", "PRI-2 · Pedir la verificación de identidad del solicitante (ME-39)", False),
    ("PRI", 7, "post", "/privacy/subject-requests/{id}/admit", "privacy.subject_requests.update", "PRI-2 · Admitir la solicitud con la identidad verificada (ME-39)", False),
    ("PRI", 7, "post", "/privacy/subject-requests/{id}/close", "privacy.subject_requests.update", "PRI-2 · Cerrar una solicitud atendida o denegada (ME-39)", False),
    ("PRI", 7, "post", "/privacy/subject-requests/{id}/export", "privacy.subject_requests.resolve", "PRI-2 · Generar la exportación estructurada de los datos del titular (acceso o portabilidad)", False),
    ("PRI", 7, "get", "/me/privacy/requests", "privacy.subject_requests.create", "PRI-2 · Mis solicitudes de derechos con su plazo", False),
    ("PRI", 7, "post", "/me/privacy/requests", "privacy.subject_requests.create", "PRI-2 · Presentar una solicitud de derechos desde el portal", False),
    ("PRI", 7, "get", "/me/privacy/data", "privacy.subject_requests.create", "PRI-7 · Descargar mis datos en formato estructurado (sin datos de terceros)", False),
    ("PRI", 7, "get", "/privacy/data-banks", "privacy.processing_register.view", "PRI-3 · Bancos de datos personales con su estado de inscripción", False),
    ("PRI", 7, "post", "/privacy/data-banks", "privacy.processing_register.update", "PRI-3 · Declarar un banco de datos personales", False),
    ("PRI", 7, "patch", "/privacy/data-banks/{id}", "privacy.processing_register.update", "PRI-3 · Editar un banco de datos (uno inscrito queda por actualizar en el registro)", False),
    ("PRI", 7, "post", "/privacy/data-banks/{id}/register", "privacy.processing_register.update", "PRI-3 · Registrar la inscripción o actualización del banco ante la autoridad", False),
    ("PRI", 7, "post", "/privacy/data-banks/{id}/cancel", "privacy.processing_register.update", "PRI-3 · Cancelar un banco de datos", False),
    ("PRI", 7, "get", "/privacy/processors", "privacy.processing_register.view", "PRI-3 · Encargados de tratamiento y transferencias", False),
    ("PRI", 7, "post", "/privacy/processors", "privacy.processing_register.update", "PRI-3 · Registrar un encargado o una transferencia", False),
    ("PRI", 7, "patch", "/privacy/processors/{id}", "privacy.processing_register.update", "PRI-3 · Editar un encargado o una transferencia", False),
    ("PRI", 7, "post", "/privacy/processors/{id}/end", "privacy.processing_register.update", "PRI-3 · Dar por terminado un encargo o una transferencia", False),
    ("PRI", 7, "get", "/privacy/officers", "privacy.processing_register.view", "PRI-3 · Oficial de datos personales de la organización o de cada empresa", False),
    ("PRI", 7, "post", "/privacy/officers", "privacy.processing_register.update", "PRI-3 · Designar al oficial de datos personales", False),
    ("PRI", 7, "post", "/privacy/officers/{id}/end", "privacy.processing_register.update", "PRI-3 · Terminar la designación del oficial de datos personales", False),
    ("PRI", 7, "get", "/privacy/inventory", "privacy.processing_register.view", "PRI-3 · Inventario para inscribir y actualizar los bancos de datos (con avisos de integraciones sin encargado)", False),
    ("PRI", 7, "post", "/privacy/incidents/{id}/receipt", "privacy.incidents.mark_notified", "PRI-4 · Adjuntar el cargo de la notificación a la autoridad", False),
    ("PRI", 7, "get", "/privacy/impact-assessments", "privacy.impact_assessments.view", "PRI-5 · Evaluaciones de impacto con su versión y responsable", False),
    ("PRI", 7, "post", "/privacy/impact-assessments", "privacy.impact_assessments.update", "PRI-5 · Registrar una evaluación de impacto (borrador)", False),
    ("PRI", 7, "get", "/privacy/impact-assessments/{id}", "privacy.impact_assessments.view", "PRI-5 · Ver una evaluación de impacto y sus versiones", False),
    ("PRI", 7, "patch", "/privacy/impact-assessments/{id}", "privacy.impact_assessments.update", "PRI-5 · Editar un borrador de evaluación de impacto", False),
    ("PRI", 7, "post", "/privacy/impact-assessments/{id}/submit", "privacy.impact_assessments.update", "PRI-5 · Enviar la evaluación a revisión", False),
    ("PRI", 7, "post", "/privacy/impact-assessments/{id}/approve", "privacy.impact_assessments.approve", "PRI-5 · Aprobar la evaluación (la versión anterior queda desactualizada)", False),
    ("PRI", 7, "post", "/privacy/impact-assessments/{id}/reject", "privacy.impact_assessments.approve", "PRI-5 · Rechazar la evaluación con motivo", False),
    ("PRI", 7, "post", "/privacy/impact-assessments/{id}/new-version", "privacy.impact_assessments.update", "PRI-5 · Abrir una versión nueva de una evaluación aprobada o rechazada", False),
    ("PRI", 7, "post", "/privacy/retention-policies/{id}/retire", "privacy.retention_policies.update", "PRI-6 · Retirar una política de retención", False),
    ("PRI", 7, "post", "/privacy/retention-policies/{id}/simulate", "privacy.retention_policies.execute", "PRI-6 · Simular la política: qué registros vencieron y cuáles quedan retenidos", False),
    ("PRI", 7, "get", "/privacy/retention-runs", "privacy.retention_policies.view", "PRI-6 · Corridas de retención (simulaciones y ejecuciones) con su informe", False),
    ("PRI", 7, "get", "/privacy/retention-runs/{id}", "privacy.retention_policies.view", "PRI-6 · Informe de una corrida de retención", False),
    ("PRI", 7, "post", "/privacy/retention-runs/{id}/approve", "privacy.retention_policies.execute", "PRI-6 · Aprobar una simulación: se ejecuta y queda su informe", False),
    ("PRI", 7, "get", "/privacy/retention-types", "privacy.retention_policies.view", "PRI-6 · Tipos de dato que admiten política de retención", False),
    ("PRI", 7, "get", "/privacy/legal-holds", "privacy.retention_policies.view", "PRI-6 · Retenciones por litigio vigentes y liberadas", False),
    ("PRI", 7, "post", "/privacy/legal-holds", "privacy.retention_policies.update", "PRI-6 · Registrar una retención por litigio (suspende el borrado)", False),
    ("PRI", 7, "post", "/privacy/legal-holds/{id}/release", "privacy.retention_policies.update", "PRI-6 · Liberar una retención por litigio", False),
    ("PRI", 7, "get", "/privacy/people/{person_id}/access-log", "privacy.people.view_access_log", "PRI-7 · Historial de accesos a los datos de una persona (registro inalterable)", False),
    ("PRI", 7, "post", "/public/privacy-requests", None, "PRI-2 · Formulario público de solicitud de derechos (queda en verificación de identidad)", True),
    ("PRI", 7, "post", "/public/privacy-requests/track", None, "PRI-2 · Consultar el estado de una solicitud con su código", True),
    ("ANA", 8, "get", "/analytics/metrics", "analytics.metrics.view", "Catálogo de indicadores disponibles", False),
    ("ANA", 8, "post", "/analytics/query", "analytics.metrics.view", "Consultar indicadores con dimensiones y filtros", False),
    ("ANA", 8, "get", "/analytics/executive", "analytics.metrics.view", "ANA-3 · Tablero ejecutivo: indicadores principales del alcance con tendencia y comparación con el periodo anterior (calculados sobre la capa analítica)", False),
    ("ANA", 8, "post", "/analytics/drill-down", "analytics.metrics.drill_down", "ANA-3 · Listado que explica un indicador (personas o vacantes), con el alcance del permiso de desglose; los indicadores sensibles solo se muestran agregados", False),
    ("ANA", 8, "get", "/analytics/filters", "analytics.metrics.view", "ANA-4 · Opciones de filtro dentro del alcance del usuario (empresas, sedes, unidades, puestos y jefes)", False),
    ("ANA", 8, "get", "/analytics/views", "analytics.metrics.view", "ANA-4 · Vistas de filtros guardadas del usuario", False),
    ("ANA", 8, "post", "/analytics/views", "analytics.metrics.view", "ANA-4 · Guardar una combinación de filtros como vista", False),
    ("ANA", 8, "delete", "/analytics/views/{id}", "analytics.metrics.view", "ANA-4 · Eliminar una vista guardada propia", False),
    ("ANA", 8, "post", "/analytics/refresh", "analytics.dashboards.update", "ANA-1 · Recargar ahora la capa analítica de la organización (queda en el registro de cargas)", False),
    ("ANA", 8, "get", "/analytics/load-runs", "analytics.metrics.view", "ANA-1 · Cargas de la capa analítica con su hora y resultado", False),
    ("ANA", 8, "get", "/analytics/default-dashboard", "analytics.dashboards.view", "ANA-5 · Tablero por defecto del usuario (propio, de su rol o la plantilla de su rol) con los datos de cada widget que puede ver", False),
    ("ANA", 8, "get", "/analytics/dashboard-templates", "analytics.dashboards.view", "ANA-5 · Plantillas de tablero por rol (RRHH, dirección, Payroll, manager) con los indicadores que el usuario puede usar", False),
    ("ANA", 8, "get", "/dashboards/{id}/render", "analytics.dashboards.view", "ANA-5 · Tablero con los datos de sus widgets; se omite el widget que quien lo mira no puede ver", False),
    ("RPT", 8, "get", "/report-sources", "reports.reports.create", "RPT-2 · Fuentes de datos del constructor y sus campos (módulos contratados y con permiso; los sensibles se marcan y sin su permiso no se pueden elegir)", False),
    ("RPT", 8, "get", "/report-catalog", "reports.reports.view", "RPT-1 · Centro de reportes predefinidos con buscador, categorías y favoritos (solo de módulos contratados y con permiso)", False),
    ("RPT", 8, "post", "/report-catalog/run", "reports.reports.run", "RPT-1 · Ejecutar un reporte predefinido con sus parámetros", False),
    ("RPT", 8, "post", "/report-catalog/export", "reports.exports.create", "RPT-1 · RPT-4 · Exportar un reporte predefinido a Excel, CSV o PDF (servicio común de exportación)", False),
    ("RPT", 8, "post", "/report-favorites", "reports.reports.view", "RPT-1 · Marcar o quitar un reporte de favoritos", False),
    ("RPT", 8, "get", "/report-runs", "reports.reports.view", "RPT-2 · RPT-5 · Ejecuciones propias y entregas programadas recibidas", False),
    ("RPT", 8, "get", "/report-runs/{id}", "reports.reports.view", "RPT-2 · RPT-5 · Resultado de una ejecución; un destinatario de una entrega ve solo lo que sus permisos vigentes permiten", False),
    ("RPT", 8, "post", "/reports/preview", "reports.reports.create", "RPT-2 · Vista previa de una definición sin guardar (un campo sensible sin permiso responde 422)", False),
    ("RPT", 8, "post", "/reports/{id}/run", "reports.reports.run", "RPT-2 · RPT-3 · Ejecutar un reporte guardado con los permisos y el alcance de quien ejecuta; sobre el límite de filas pasa a segundo plano", False),
    ("RPT", 8, "post", "/reports/{id}/export", "reports.exports.create", "RPT-4 · Exportar un reporte guardado a Excel, CSV o PDF (queda registrada con la definición usada)", False),
    ("RPT", 8, "put", "/reports/{id}/shares", "reports.reports.share", "RPT-4 · Compartir un reporte con personas o roles (de solo ejecución o con edición)", False),
    ("RPT", 8, "post", "/reports/{id}/schedules", "reports.reports.schedule", "RPT-5 · Programar la entrega automática de un reporte (periodicidad, destinatarios, formato y canal)", False),
    ("RPT", 8, "patch", "/reports/{id}/schedules/{schedule_id}", "reports.reports.schedule", "RPT-5 · Cambiar una programación propia", False),
    ("RPT", 8, "delete", "/reports/{id}/schedules/{schedule_id}", "reports.reports.schedule", "RPT-5 · Desactivar una programación propia", False),
    ("ALE", 8, "get", "/analytics/turnover-risk", "analytics.turnover_risk.view", "ALE-4 · Riesgo de rotación con factores explicados: por colaborador de su alcance, puntaje, nivel, factores con peso, valor y contribución, explicación y rótulo de estimación (is_estimate); meta.weights con los pesos normalizados. No dispara acciones. 409 impact_assessment_required sin evaluación de impacto de perfilamiento aprobada (related_feature turnover_risk)", False),
    ("ALE", 8, "post", "/alert-rules/evaluate", "alerts.rules.update", "ALE-1 · Evaluar ahora las reglas activas: levanta, actualiza (misma causa, misma alerta) y resuelve solas las alertas cuya causa desapareció", False),
    ("ALE", 8, "post", "/alerts/{id}/assign", "alerts.alerts.assign", "ALE-3 · Asignar la alerta a una persona que puede ver alertas (user_id); queda reconocida y auditada", False),
    ("ALE", 8, "post", "/alerts/{id}/feedback", "alerts.alerts.view", "ALE-3 · Retroalimentación de la alerta: útil o no (useful) con comentario opcional", False),
    ("IAR", 8, "post", "/ai/help-assistant/ask", "ai.help_assistant.use", "Preguntar al asistente de ayuda; responde solo con artículos visibles para el usuario y los cita (403 feature_not_enabled si el asistente no está habilitado para el usuario; 429 al llegar al límite de preguntas)", False),
    ("IAR", 8, "post", "/ai/help-assistant/answers/{id}/feedback", "ai.help_assistant.use", "Valorar una respuesta del asistente de ayuda", False),
    ("IAR", 8, "get", "/ai/help-assistant/quality", "ai.usage_logs.view", "Calidad del asistente de ayuda: preguntas sin respuesta y respuestas mal valoradas (IAR-11)", False),
    ("IAR", 8, "get", "/ai/help-assistant/availability", "-", "Si el asistente de ayuda está disponible para el usuario actual (plan, organización y rol)", False),
    ("IAR", 8, "get", "/ai/availability", "-", "IAR-10 · Casos de uso de IA disponibles para el usuario actual (help_assistant, help_assistant_personal, drafting, summaries, data_query) con su límite restante; si no está activo, la función no aparece (RN-IAR-05)", False),
    ("IAR", 8, "post", "/ai/help-assistant/my-data", "ai.help_assistant.use_personal_data", "IAR-12 · Preguntar al asistente por los datos propios (question, employment_id propio opcional): saldo de vacaciones o última boleta publicada con herramientas tipadas; una relación ajena da 404; caso de uso aparte (403 feature_not_enabled si no está activo)", False),
    ("IAR", 8, "get", "/ai/drafts", "ai.drafts.create", "IAR-4 · Mis borradores de IA (filter[status]: proposed, accepted, edited, rejected)", False),
    ("IAR", 8, "post", "/ai/drafts", "ai.drafts.create", "IAR-4 · Pedir un borrador de IA (kind: job_description, announcement, interview_questions o feedback; instructions; subject_type job_profile o employment y subject_id opcionales, solo si el usuario puede verlos). Queda como borrador de IA hasta que una persona lo acepte", False),
    ("IAR", 8, "get", "/ai/drafts/{id}", "ai.drafts.create", "IAR-4 · Ver un borrador propio", False),
    ("IAR", 8, "post", "/ai/drafts/{id}/regenerate", "ai.drafts.create", "IAR-4 · Regenerar un borrador propuesto: el anterior queda rechazado y enlazado (previous_suggestion_id)", False),
    ("IAR", 8, "post", "/ai/drafts/{id}/accept", "ai.drafts.create", "IAR-4 · Aceptar el borrador tal cual o con el texto editado (text): no publica ni ejecuta nada (IAR-8)", False),
    ("IAR", 8, "post", "/ai/drafts/{id}/discard", "ai.drafts.create", "IAR-4 · Descartar el borrador (reason opcional)", False),
    ("IAR", 8, "post", "/ai/summaries/candidates/{candidate_id}", "ai.summaries.create", "IAR-5 · Resumen de IA del CV citando sus párrafos; no puntúa, no descarta ni ordena candidatos (exige además recruiting.candidates.view)", False),
    ("IAR", 8, "post", "/ai/summaries/surveys/{survey_id}/comments", "ai.summaries.create", "IAR-5 · Resumen de IA de los comentarios abiertos de una encuesta citando comentarios por número; 409 below_anonymity_threshold si no se alcanza el umbral de anonimato (exige además engagement.surveys.comments.view)", False),
    ("IAR", 8, "post", "/ai/summaries/payroll-periods/{period_id}", "ai.summaries.create", "IAR-5 · PER-7 · Ayudante de planilla: explica en lenguaje claro los hallazgos sin revisar del último cálculo, citándolos; no calcula, no revisa ni cierra. Al proveedor no viajan nombres ni montos (exige además payroll.results.view)", False),
    ("IAR", 8, "post", "/ai/data-query", "ai.conversations.query_data", "IAR-6 · Consulta en lenguaje natural (question): la IA elige un indicador tipado (no genera SQL) que corre con los permisos y el alcance del usuario; responde con la cifra, su definición, los filtros y el enlace al detalle, o dice que la pregunta excede sus permisos sin revelar datos", False),
    ("IAR", 8, "post", "/ai/metrics/explain", "ai.conversations.query_data", "IAR-7 · Explicar la variación de un indicador (metric: headcount, joiners, leavers, turnover_rate; period: month, quarter, year) frente al periodo anterior, citando las cifras", False),
    ("IAR", 8, "get", "/ai/tools", "ai.conversations.query_data", "IAR-8 · Herramientas que la IA puede usar (todas de solo lectura) con si el usuario tiene permiso; meta.forbidden_actions lista las acciones de alto impacto que la IA nunca ejecuta", False),
    ("WHA", 9, "post", "/channels/whatsapp/webhook", None, "Entrada de mensajes del proveedor de WhatsApp (firma verificada)", True),
    ("WHA", 9, "get", "/channels/whatsapp/webhook", None, "WHA-1 · Comprobación de la dirección del webhook que hace Meta (hub.mode, hub.verify_token, hub.challenge): responde el reto en texto", True),
    ("WHA", 9, "get", "/channels/whatsapp/settings", "integrations.whatsapp.view", "Configuración del canal WhatsApp", False),
    ("WHA", 9, "put", "/channels/whatsapp/settings", "integrations.whatsapp.update", "Guardar configuración del canal WhatsApp", False),
    ("WHA", 9, "post", "/channels/whatsapp/connect", "integrations.whatsapp.update", "WHA-1 · Conectar el número con Meta: comprueba el número y pide a Meta que envíe los mensajes a la dirección de la organización; 409 si faltan datos", False),
    ("WHA", 9, "get", "/me/whatsapp", "integrations.whatsapp.use", "WHA-1 · Mi número de WhatsApp vinculado (solo los últimos cuatro dígitos) y si el canal está activo", False),
    ("WHA", 9, "post", "/me/whatsapp/unlink", "integrations.whatsapp.use", "WHA-1 · Desvincular mi número de WhatsApp (pérdida o cambio de teléfono); 409 si no está vinculado", False),
    ("WHA", 9, "get", "/whatsapp/contacts", "integrations.whatsapp.view", "WHA-1 · Números vinculados al autoservicio por WhatsApp (enmascarados)", False),
    ("WHA", 9, "post", "/whatsapp/contacts/{id}/revoke", "integrations.whatsapp.update", "WHA-1 · RN-WHA-06 · RRHH revoca un número vinculado (pérdida, robo o cambio); 409 si no está vinculado", False),
    ("WHA", 9, "get", "/whatsapp/conversations", "integrations.whatsapp.view_conversations", "WHA-2 · RN-WHA-07 · Conversaciones derivadas a RRHH con su contexto y últimos mensajes", False),
    ("WHA", 9, "post", "/whatsapp/conversations/{id}/close", "integrations.whatsapp.view_conversations", "WHA-2 · Cerrar una conversación derivada ya atendida; 409 si ya está cerrada", False),
    ("WHA", 9, "get", "/public/whatsapp-links/{token}/file", None, "WHA-3 · RN-WHA-03 · Abrir la boleta o constancia con el enlace de un solo uso enviado por WhatsApp (404 si venció o ya se usó)", True),
    ("INT", 9, "get", "/integrations/health", "integrations.connections.view", "INT-1 · Salud de todos los conectores (ok, degradado, caído o sin datos) con su último error y fallos seguidos", False),
    ("INT", 9, "get", "/integration-connectors", "integrations.connections.view", "INT-1 · Catálogo de conectores por categoría con los campos de configuración y credenciales, qué datos lee y escribe y qué recursos sincroniza; installed indica cuántas veces está instalado", False),
    ("INT", 9, "get", "/integrations/{id}/sync-runs", "integrations.connections.view", "INT-1 · Ejecuciones de sincronización de la integración (más recientes primero) con resultado, registros, fallidos y errores", False),
    ("INT", 9, "get", "/integrations/{id}/devices", "integrations.connections.view", "INT-4 · Relojes vinculados a la integración con su estado, última sincronización, trabajadores habilitados y marcas sin mapear", False),
    ("INT", 9, "post", "/auth/sso/discover", None, "INT-5 · Según el correo, indica si su dominio usa SSO (y si lo obliga) y devuelve la URL de autorización del proveedor con un state de un solo uso", True),
    ("INT", 9, "post", "/auth/sso/{connection_id}/callback", None, "INT-5 · Respuesta del proveedor de identidad (code y state): abre la sesión; aprovisiona al usuario si la conexión lo permite; 422 sso_user_not_found o sso_invalid_response", True),
    ("INT", 9, "get", "/me/calendar-links", "-", "INT-6 · Calendarios corporativos conectados por el usuario y las integraciones de calendario activas de la organización", False),
    ("INT", 9, "post", "/me/calendar-links", "-", "INT-6 · Conectar (o reconectar) el calendario propio a una integración de calendario activa (integration_id, account_email, block_absences, sync_meetings)", False),
    ("INT", 9, "post", "/me/calendar-links/{id}/revoke", "-", "INT-6 · Desconectar el calendario propio; 409 si ya estaba desconectado", False),
    ("INT", 9, "post", "/payroll-payment-batches/{id}/request-transmission", "integrations.bank.request_transmission", "INT-3 · Pedir el envío del lote generado por la conexión directa del banco (integration_id); queda pendiente de la aprobación de otra persona. El archivo sigue disponible como alternativa", False),
    ("INT", 9, "post", "/payroll-payment-batches/{id}/approve-transmission", "integrations.bank.approve_transmission", "INT-3 · Aprobar el envío (segunda persona: 409 same_approver si es quien lo pidió); el lote pasa a enviado y sale por la bandeja de salida sin duplicarse en un reintento", False),
    ("INT", 9, "post", "/payroll-payment-batches/{id}/fetch-results", "integrations.bank.request_transmission", "INT-3 · Leer el resultado del banco y conciliar el lote pago por pago (pagados y rechazados con motivo); confirma el lote", False),
    ("INT", 9, "get", "/candidates/{id}/external-assessments", "integrations.assessments.view", "INT-7 · Evaluaciones externas y verificaciones de antecedentes del candidato con su estado y resultado (dato sensible: su lectura queda registrada)", False),
    ("INT", 9, "post", "/candidates/{id}/external-assessments", "integrations.assessments.request", "INT-7 · Pedir una evaluación externa o verificación (integration_id, kind, application_id; consent_confirmed obligatorio para antecedentes penales y crediticios); sale por la bandeja de salida", False),
    ("INT", 2, "post", "/integrations/biometric/{device_id}/punches", None, "ASI-7 · Entrada de marcas desde un reloj o conector (sin sesión, credencial del dispositivo en X-Device-Token): JSON punches: [{device_user_id, punched_at (ISO 8601; sin zona = hora local del reloj), kind?}] o archivo del reloj (multipart file). Idempotente por dispositivo, identificador y hora; sin mapeo va a la bandeja. Formato en docs/integraciones/relojes-biometricos.md", True),
    ("ORG", 1, "post", "/cost-centers/{id}/close", "org.cost_centers.update", "Cerrar un centro de costo desde una fecha (closed_on, último día que admite imputaciones); cerrado no admite nuevas asignaciones ni distribuciones", False),
    ("ORG", 1, "post", "/cost-centers/{id}/reopen", "org.cost_centers.update", "Reabrir un centro de costo cerrado", False),
    ("ORG", 1, "get", "/employments/{employment_id}/cost-distributions", "people.assignments.view", "Historia de la distribución de una relación laboral entre centros de costo (de la más reciente a la más antigua); con as_of devuelve solo la vigente a esa fecha", False),
    ("ORG", 1, "post", "/employments/{employment_id}/cost-distributions", "people.assignments.create", "Registrar una distribución entre centros de costo desde valid_from (cierra la vigente el día anterior); las líneas suman 100 % (RN-ORG-06)", False),
    ("ORG", 1, "get", "/org-units/{id}/history", "org.units.view", "Historia de la estructura de una unidad (superior, nombre, nivel, responsable y centro de costo por vigencia, incluidos cambios programados)", False),
    ("ORG", 1, "get", "/org-units/{id}/impact", "org.units.view", "Impacto de mover o archivar una unidad: subunidades, posiciones activas y personas de la rama", False),
    ("POS", 1, "post", "/positions/{id}/reject", "org.positions.approve", "Rechazar una posición propuesta con motivo; pasa a cerrada (ME-03)", False),
    ("POS", 1, "post", "/positions/{id}/open-recruitment", "org.positions.update", "Abrir reclutamiento sobre una posición aprobada o vacante; no procede si está congelada o cerrada (RN-POS-03)", False),
    ("POS", 1, "post", "/positions/{id}/cancel-recruitment", "org.positions.update", "Cancelar el reclutamiento sin contratación; la posición vuelve a vacante", False),
    ("POS", 1, "get", "/positions/{id}/occupants", "org.positions.view", "Historia de ocupantes de la posición (asignaciones con vigencia), del más reciente al más antiguo; con as_of solo los vigentes a ese día", False),
    ("POS", 1, "get", "/positions/{id}/status-events", "org.positions.view", "Historial inalterable de estados de la posición con acción, motivo, autor y fecha efectiva (POS-2)", False),
    ("POS", 1, "get", "/positions/{id}/reporting-line", "org.positions.view", "Línea de reporte derivada de la posición jefe (o del responsable de la unidad), de la más cercana a la más alta, con su ocupante", False),
    ("POS", 1, "get", "/position-options", "org.positions.view", "Opciones para el formulario de posiciones: puestos, empresas, unidades, sedes, centros de costo y posiciones jefe activos", False),
    # POS-3 · Solicitudes de posición (ME-04): se aprueban o rechazan en el centro de aprobaciones (motor WFL).
    ("POS", 1, "get", "/position-requests", "org.position_requests.view", "Solicitudes de posición: las propias; con org.positions.approve, todas las del alcance. El costo estimado (estimated_cost) solo viaja con org.positions.budget.view o al solicitante", False),
    ("POS", 1, "post", "/position-requests", "org.position_requests.create", "Registrar una solicitud de posición en borrador (puesto, unidad, motivo, cantidad, fecha y costo estimado)", False),
    ("POS", 1, "get", "/position-requests/{id}", "org.position_requests.view", "Ver una solicitud de posición con su aprobación, el presupuesto disponible de la unidad y las posiciones que creó", False),
    ("POS", 1, "patch", "/position-requests/{id}", "org.position_requests.create", "Editar una solicitud en borrador (solo el solicitante)", False),
    ("POS", 1, "post", "/position-requests/{id}/submit", "org.position_requests.create", "Enviar la solicitud al flujo de aprobación configurado; si supera el presupuesto disponible de la unidad se marca over_budget y el flujo puede exigir un nivel adicional (RN-POS-05)", False),
    ("POS", 1, "post", "/position-requests/{id}/cancel", "org.position_requests.create", "Cancelar una solicitud en borrador o en aprobación (anula los pasos pendientes)", False),
    # POS-4 · Presupuesto de dotación y desviaciones.
    ("POS", 1, "get", "/headcount-budgets", "org.headcount_plans.view", "Presupuestos de dotación por unidad y periodo (plazas y costo mensual; el costo solo con org.positions.budget.view)", False),
    ("POS", 1, "post", "/headcount-budgets", "org.headcount_plans.create", "Registrar el presupuesto de una unidad desde una fecha; cierra el presupuesto vigente de la unidad", False),
    ("POS", 1, "get", "/headcount-budgets/{id}", "org.headcount_plans.view", "Ver un presupuesto de dotación", False),
    ("POS", 1, "patch", "/headcount-budgets/{id}", "org.headcount_plans.update", "Corregir un presupuesto de dotación (plazas, costo, notas)", False),
    ("POS", 1, "get", "/headcount-scenarios/compare", "org.headcount_plans.view", "Comparar escenarios lado a lado (ids=a,b,...): plazas, ocupadas, vacantes, congeladas, agregadas y quitadas por escenario y por unidad; el costo proyectado solo con org.positions.budget.view", False),
    ("POS", 1, "post", "/headcount-scenarios/{id}/lines", "org.headcount_plans.update", "Agregar plazas nuevas al escenario en borrador (org_unit_id, job_profile_id, site_id, planned_count, planned_start_on, title, projected_cost)", False),
    ("POS", 1, "patch", "/headcount-scenario-lines/{id}", "org.headcount_plans.update", "Cambiar una línea del escenario en borrador: change (baseline, freeze o remove en las posiciones reales; add o remove en las nuevas), planned_count, planned_start_on, projected_cost, notes", False),
    ("POS", 1, "post", "/headcount-scenarios/{id}/submit", "org.headcount_plans.submit", "Enviar el escenario a revisión", False),
    ("POS", 1, "post", "/headcount-scenarios/{id}/approve", "org.headcount_plans.approve", "Aprobar el escenario (no cambia posiciones reales)", False),
    ("POS", 1, "post", "/headcount-scenarios/{id}/return", "org.headcount_plans.approve", "Devolver el escenario a borrador (reason)", False),
    ("POS", 1, "post", "/headcount-scenarios/{id}/apply", "org.headcount_plans.approve", "Aplicar el escenario aprobado (RN-POS-08): crea solicitudes de posición en borrador por lo agregado y congela o cierra las posiciones marcadas; lo que no se pudo aplicar queda en applied_summary con su motivo", False),
    ("POS", 1, "post", "/headcount-scenarios/{id}/archive", "org.headcount_plans.close", "Archivar el escenario", False),
    ("POS", 1, "get", "/headcount/positions", "org.positions.view", "Desviación explicada por posición de una unidad: base del costo (sueldo del ocupante, punto medio de la banda o costo presupuestado), cargas y si entra en el presupuesto; los montos solo con org.positions.budget.view", False),
    ("ORG", 1, "get", "/org-unit-options", "org.units.view", "Opciones para el formulario de unidades: niveles, posiciones que pueden ser responsables y centros de costo activos", False),
    ("ORG", 1, "get", "/org-unit-types", "org.units.view", "Niveles de unidad con los nombres de la organización (gerencia, área, departamento…), en orden", False),
    ("ORG", 1, "post", "/org-unit-types", "org.units.update", "Agregar un nivel de unidad propio", False),
    ("ORG", 1, "patch", "/org-unit-types/{id}", "org.units.update", "Renombrar o reordenar un nivel de unidad", False),
    ("AUS", 2, "get", "/absence-types/{id}/rules", "time.absence_types.view", "Historia de las reglas de un tipo de ausencia (vigencias de la más reciente a la más antigua)", False),
    # VAC-1 · Políticas de vacaciones: crear y cambiar con vigencia, archivar y restaurar, historia de reglas y límites legales.
    ("VAC", 2, "post", "/vacation-policies", "time.vacation_policies.update", "Crear una política de vacaciones (alcance por empresa, régimen y categoría; reglas desde effective_from). Días por año vacíos = los del régimen en los parámetros legales; una regla menor que la ley verificada responde 422 y lo «por validar» vuelve en meta.warnings", False),
    ("VAC", 2, "patch", "/vacation-policies/{id}", "time.vacation_policies.update", "Cambiar nombre o alcance y registrar reglas nuevas desde effective_from: se cierra la regla vigente y se inserta otra (nunca se sobrescribe la historia)", False),
    ("VAC", 2, "post", "/vacation-policies/{id}/archive", "time.vacation_policies.update", "Archivar la política: deja de aplicarse en los cálculos nuevos; los periodos ya ganados no cambian", False),
    ("VAC", 2, "post", "/vacation-policies/{id}/restore", "time.vacation_policies.update", "Restaurar una política archivada", False),
    ("VAC", 2, "get", "/vacation-policies/{id}/rules", "time.vacation_policies.view", "Historia de las reglas de la política (vigencias de la más reciente a la más antigua)", False),
    ("VAC", 2, "get", "/vacation-legal-limits", "time.vacation_policies.view", "Límites legales del régimen a una fecha (días por año, plazo de goce, récord, venta, fraccionamiento y adelanto), cada uno con su estado de validación", False),
    # VAC-2 · Movimientos que explican el saldo (libro de solo inserción).
    ("VAC", 2, "get", "/vacation-balances/{id}/ledger", "time.vacation_balances.view", "Movimientos del libro de vacaciones de la relación (devengo, reservas, goce, ajustes, liquidación), del más reciente al más antiguo; el saldo es su suma", False),
    # AUS-2 · Ausencias: simulación, registro directo de RRHH y sustentos.
    ("VAC", 2, "post", "/vacation-requests/simulate", "time.vacation_requests.create", "Simular una solicitud de vacaciones sin registrarla: días que descuenta según la política (calendario o hábiles, sin descanso semanal ni feriados de la sede), saldo disponible y adelanto, problemas que impedirían enviarla (saldo, anticipación, fraccionamiento, solapes, planilla cerrada) y avisos (adelanto, cobertura del equipo, reglas por validar)", False),
    ("VAC", 2, "post", "/vacation-requests/{id}/register", "time.vacation_requests.validate", "RRHH registra la solicitud directamente aprobada, sin flujo: reserva los días en el libro (RN-VAC-03); admite excepción de anticipación o fraccionamiento con motivo y periodos de planilla cerrados como ajuste", False),
    ("VAC", 2, "get", "/vacation-requests/{id}/overlaps", "time.vacation_requests.view", "Cruces de la solicitud con su unidad antes de aprobar (VAC-4): personas ausentes en esas fechas (con el alcance de quien consulta) y tramos en que se supera el máximo de ausentes simultáneos", False),
    ("VAC", 2, "get", "/team-calendar", "time.vacation_requests.view", "Calendario de ausencias del equipo (VAC-4): vacaciones y ausencias aprobadas y en trámite por persona y día, con el alcance del usuario; en alcance propio, solo los compañeros de su unidad y lo aprobado, sin tipo ni motivo. Incluye ausentes por día y alertas de cobertura por unidad (vacaciones.maximo_ausentes_simultaneos)", False),
    # VAC-5 · Programación anual y vacaciones acumuladas.
    ("VAC", 2, "post", "/vacation-schedules", "time.vacation_requests.schedule", "Abrir la campaña del rol anual de una empresa y un año (legal_entity_id, year, name); 409 si ya existe", False),
    ("VAC", 2, "post", "/vacation-schedules/{id}/close", "time.vacation_requests.schedule", "Cerrar la campaña del rol anual: no recibe más propuestas", False),
    ("VAC", 2, "post", "/vacation-schedules/{id}/reopen", "time.vacation_requests.schedule", "Reabrir la campaña del rol anual", False),
    ("VAC", 2, "get", "/vacation-schedules/{id}/lines", "time.vacation_requests.view", "Fechas propuestas del rol anual con su estado, con el alcance del usuario (el trabajador ve las suyas)", False),
    ("VAC", 2, "post", "/vacation-schedules/{id}/lines", "time.vacation_requests.schedule", "Proponer fechas a un trabajador de la empresa (employment_id, starts_on, ends_on); devuelve los días según la política y avisos (saldo que aún no alcanza, fraccionamiento). 409 si la campaña está cerrada", False),
    ("VAC", 2, "post", "/vacation-schedules/{id}/convert", "time.vacation_requests.validate", "Convertir las fechas confirmadas en solicitudes aprobadas (registradas por RRHH con las reglas del libro); devuelve las convertidas y las que no procedieron con su motivo", False),
    ("VAC", 2, "post", "/vacation-schedule-lines/{id}/confirm", "time.vacation_requests.create", "El trabajador confirma las fechas propuestas", False),
    ("VAC", 2, "post", "/vacation-schedule-lines/{id}/decline", "time.vacation_requests.create", "El trabajador declina las fechas propuestas con su motivo (note)", False),
    ("VAC", 2, "post", "/vacation-schedule-lines/{id}/withdraw", "time.vacation_requests.schedule", "Retirar una propuesta antes de convertirla", False),
    ("VAC", 2, "get", "/vacation-accumulation-alerts", "time.vacation_balances.view", "Trabajadores con vacaciones acumuladas (RN-VAC-09, RN-VAC-10): periodos con saldo, desde cuándo, vencidos y por vencer (vacaciones.aviso_vencimiento_dias), con explicación; alcance del usuario", False),
    # VAC-6 · Fraccionamiento, adelanto y venta de vacaciones con documento firmado.
    ("VAC", 2, "post", "/vacation-agreements", "time.vacation_balances.adjust", "Crear un acuerdo de fraccionamiento, adelanto o venta (employment_id, kind, days, period_id, effective_on, notes). Adelanto y venta exigen que la política los permita y el tope legal validado (422 legal_parameter_pending); la venta, días ganados disponibles", False),
    ("VAC", 2, "post", "/vacation-agreements/{id}/issue", "time.vacation_balances.adjust", "Emitir el acuerdo en PDF al legajo (o volver a emitirlo como versión nueva)", False),
    ("VAC", 2, "post", "/vacation-agreements/{id}/register-signature", "time.vacation_balances.adjust", "Registrar el ejemplar firmado (multipart: file, signed_on): el acuerdo queda vigente; la venta descuenta el saldo («sold») y deja el concepto de planilla", False),
    ("VAC", 2, "post", "/vacation-agreements/{id}/cancel", "time.vacation_balances.adjust", "Anular el acuerdo antes de firmarse (reason)", False),
    ("VAC", 2, "get", "/vacation-agreements/{id}/document", "time.vacation_balances.view", "Descargar el documento vigente del acuerdo (generado o firmado)", False),
    ("AUS", 2, "post", "/absences/simulate", "time.absences.create", "Simular una ausencia sin registrarla: días calendario y hábiles (sin descanso semanal ni feriados de la sede), horas, reglas del tipo vigentes, problemas que impedirían enviarla y avisos", False),
    ("AUS", 2, "post", "/absences/{id}/register", "time.absences.create_for_others", "RRHH registra la ausencia directamente, sin flujo: queda aprobada (o pendiente de sustento por el plazo del tipo, RN-AUS-01); admite excepción al tope con motivo (RN-AUS-07) y periodos de planilla cerrados como ajuste (RN-AUS-08)", False),
    ("AUS", 2, "post", "/absences/{id}/attachments", "time.absences.update", "Adjuntar un sustento (multipart: file, label; PDF, PNG o JPEG). Si la ausencia esperaba el documento, la enviada por el titular pasa a aprobación y la registrada por RRHH queda aprobada", False),
    ("AUS", 2, "get", "/absences/{id}/attachments/{attachment_id}", "time.absences.view", "Descargar un sustento (en tipos confidenciales exige time.absences.medical_certificate.view o ser el titular; se registra la descarga)", False),
    ("AUS", 2, "get", "/absences/{id}/medical-certificate", "time.absences.medical_certificate.view", "AUS-3 · Certificado médico del descanso (CITT o particular): tipo, número y diagnóstico (sensibles, x-sensitive-fields de AbsenceMedicalCertificate: certificate_number, diagnosis; la lectura queda en data_access_logs), emisor, fecha, días otorgados frente a los días del descanso y origen laboral", False),
    ("AUS", 2, "put", "/absences/{id}/medical-certificate", "time.absences.create_for_others", "AUS-3 · Registrar o corregir el certificado médico (kind citt|private, certificate_number, issuer, diagnosis, issued_on, days_granted, is_work_related, validated). Exige además time.absences.medical_certificate.view (403); 422 not_medical_absence si el tipo no genera subsidio. Número y diagnóstico se guardan cifrados y no van a la auditoría", False),
    ("AUS", 2, "get", "/employments/{employment_id}/medical-leave-summary", "time.absences.manage_subsidy", "AUS-3 · Acumulado anual de descansos médicos del trabajador: umbral a cargo del empleador (parámetro descanso_medico_dias_cargo_empleador, «por validar» si no tiene valor), días acumulados, del empleador y de subsidio, si se alcanzó el umbral y cada descanso con su expediente", False),
    # AUS-5 · AUS-6 · Resumen de ausencias del periodo (incidencias para planilla) con cada día explicado y los días remotos.
    ("AUS", 2, "get", "/employments/{employment_id}/absence-summary", "time.absences.view", "AUS-6 · Resumen de ausencias del trabajador en el periodo (hasta 93 días): cada día explicado (fuera de la relación, descanso, feriado, laborado, laborado en remoto por acuerdo o por trabajo remoto aprobado, ausencia con su efecto: pagada, sin goce, a cargo del empleador o subsidio; permisos por horas), totales por tipo con su concepto de planilla, incidencias importadas, huella reproducible y, si el periodo se cerró, las diferencias contra el último cierre. Un tipo confidencial se muestra genérico sin permiso de datos de salud", False),
    ("AUS", 2, "post", "/absence-summaries/close", "time.absences.create_for_others", "AUS-6 · Cerrar (congelar) el resumen de ausencias de un periodo para las relaciones laborales del alcance (opcional: empresa o lista de relaciones); volver a cerrar sin cambios no agrega nada y un cambio posterior se informa como diferencia", False),
    ("AUS", 2, "get", "/absence-subsidies", "time.absences.manage_subsidy", "AUS-3 · Expedientes de subsidio (reembolso ante la seguridad social) en el alcance: estado, días de subsidio, plazo de presentación (parámetro subsidio_reembolso_plazo_meses), montos {amount, currency} y acciones permitidas", False),
    ("AUS", 2, "get", "/absence-subsidies/{id}", "time.absences.manage_subsidy", "AUS-3 · Ver un expediente de subsidio", False),
    ("AUS", 2, "post", "/absence-subsidies/{id}/file", "time.absences.manage_subsidy", "AUS-3 · Presentar el expediente (filed_on, filing_reference, amount_requested {amount, currency}); también vuelve a presentar uno observado. 409 invalid_transition fuera de por presentar u observado", False),
    ("AUS", 2, "post", "/absence-subsidies/{id}/observe", "time.absences.manage_subsidy", "AUS-3 · Registrar la observación de la seguridad social (reason)", False),
    ("AUS", 2, "post", "/absence-subsidies/{id}/approve", "time.absences.manage_subsidy", "AUS-3 · Registrar la aprobación del subsidio (amount_approved {amount, currency})", False),
    ("AUS", 2, "post", "/absence-subsidies/{id}/reject", "time.absences.manage_subsidy", "AUS-3 · Registrar el rechazo del subsidio (reason)", False),
    ("AUS", 2, "post", "/absence-subsidies/{id}/reimburse", "time.absences.manage_subsidy", "AUS-3 · Registrar el reembolso recibido (reimbursed_on, amount_reimbursed {amount, currency})", False),
    ("WLB", 9, "get", "/branding", "settings.branding.view", "Marca de la organización", False),
    ("WLB", 9, "put", "/branding", "settings.branding.update", "Guardar marca de la organización", False),
    ("WLB", 9, "post", "/branding/assets", "settings.branding.update", "WLB-1 · Subir el logotipo (claro u oscuro) o el favicon", False),
    ("WLB", 9, "get", "/branding/domains", "settings.branding.view", "WLB-2 · Dominios de la organización y su verificación", False),
    ("WLB", 9, "post", "/branding/domains", "settings.branding.manage_domain", "WLB-2 · Agregar un dominio propio (queda sin verificar)", False),
    ("WLB", 9, "post", "/branding/domains/{id}/verify", "settings.branding.manage_domain", "WLB-2 · Comprobar la propiedad del dominio por DNS", False),
    ("WLB", 9, "post", "/branding/domains/{id}/make-primary", "settings.branding.manage_domain", "WLB-2 · Usar el dominio verificado como principal (los anteriores redirigen)", False),
    ("WLB", 9, "delete", "/branding/domains/{id}", "settings.branding.manage_domain", "WLB-2 · Quitar un dominio propio que no es el principal", False),
    ("WLB", 9, "get", "/public/branding", None, "WLB-1 · WLB-2 · Marca aplicada y dominio principal de la organización del host", True),
    ("WLB", 9, "get", "/public/branding/logo", None, "WLB-1 · Logotipo (kind=logo|logo_dark) o favicon (kind=favicon) de la marca aplicada", True),
    ("API", 9, "get", "/events", "integrations.events.view", "API-4 · Catálogo de eventos publicables por webhook: nombre, recurso que el receptor consulta por la API, campos del cuerpo (solo identificadores y fechas, RN-API-04) y permiso para leer el detalle", False),
    ("API", 9, "post", "/mcp", "ai.mcp.use", "API-5 · Servidor MCP (JSON-RPC 2.0 sobre HTTP; un mensaje o un lote): initialize, ping, tools/list y tools/call. Herramientas de solo consulta con los permisos del usuario que autorizó (RN-API-07); cada llamada queda en la bitácora de IA. Las notificaciones responden 202 sin cuerpo", False),
    ("API", 9, "get", "/mcp/authorizations", "ai.mcp.use", "API-5 · Asistentes de IA que el propio usuario conectó por MCP (tokens «mcp» a su nombre)", False),
    ("API", 9, "post", "/mcp/authorizations", "ai.mcp.use", "API-5 · Consentimiento: autorizar un asistente externo (client_name, expires_in_days hasta mcp.dias_vigencia_token). Crea un token «mcp» con ai.mcp.use y los permisos de lectura de las herramientas que el usuario puede usar; el secreto (token) se muestra una sola vez junto a mcp_url", False),
    ("API", 9, "post", "/mcp/authorizations/{id}/revoke", "ai.mcp.use", "API-5 · Revocar la conexión de un asistente propio (409 si ya estaba revocada)", False),
    ("API", 9, "get", "/api-scopes", "identity.api_tokens.create", "API-1 · Alcances que el usuario puede conceder a un token: sus permisos de acción y de campo (RN-API-02), con módulo y si son sensibles. También se admite el prefijo «modulo.recurso.*»", False),
    ("API", 9, "get", "/api-request-logs", "identity.api_tokens.view", "API-3 · Registro de llamadas de los tokens (filter[api_token_id], filter[status]=success|error, filter[from], filter[to]; por defecto los últimos 30 días): método, ruta sin ids, estado, latencia y fecha, con el resumen del periodo en meta.summary", False),
    ("API", 9, "get", "/public/developer/openapi", None, "API-2 · Contrato OpenAPI completo de la API (YAML), base de la referencia del portal de desarrolladores", True),
    ("API", 9, "get", "/public/developer/reference", None, "API-2 · Índice navegable de la referencia generado desde el contrato: operaciones por grupo con resumen y permiso (sin la consola SaaS)", True),
    ("API", 9, "get", "/public/developer/changelog", None, "API-2 · API-3 · Registro de cambios, versiones con su estado y fechas de retiro, y política de versionado (RN-API-06)", True),
    ("API", 9, "get", "/public/developer/sandbox", None, "API-2 · Entorno de pruebas: dirección de la organización de demostración (datos ficticios) y si el host actual lo es", True),
    # NOM-2 · Régimen laboral de la relación con vigencia: heredado de la empresa, modificable por trabajador.
    ("NOM", 3, "get", "/employments/{employment_id}/payroll-regime", "payroll.regimes.view", "NOM-2 · Régimen laboral vigente a una fecha (as_of) con su origen (propio del trabajador o de la empresa), si el paquete del país lo soporta, e historia", False),
    ("NOM", 3, "post", "/employments/{employment_id}/payroll-regime", "people.employments.update", "NOM-2 · Cambiar el régimen laboral del trabajador desde una fecha efectiva (labor_regime_code, valid_from, reason): cierra el tramo vigente y abre otro; micro y pequeña empresa exigen la acreditación vigente de la empresa (RN-NOM-19)", False),
    # NOM-3 · NOM-4 · NOM-5 · Motor: revisión de fórmulas, orden de cálculo y banco de pruebas sin guardar.
    ("NOM", 3, "post", "/payroll-formulas/validate", "payroll.concepts.test", "NOM-3 · Revisar una fórmula antes de guardarla (formula, concept_code?, as_of?): sintaxis, funciones, datos, conceptos, incidencias y parámetros existentes y que no forme un ciclo; devuelve valid, errors con posición, references y el orden resultante", False),
    ("NOM", 3, "get", "/payroll-calculation-order", "payroll.concepts.view", "NOM-4 · Orden determinista de cálculo de los conceptos vigentes a la fecha con sus dependencias (opcional: régimen y tipo de proceso); 422 cycle con los conceptos del ciclo", False),
    ("NOM", 3, "post", "/payroll-test-bench", "payroll.concepts.test", "NOM-5 · Banco de pruebas: calcular una relación en un periodo (hasta 93 días) sin guardar nada, opcionalmente con datos e incidencias hipotéticos; devuelve contexto (tramos, días, ausencias), líneas con su traza (fórmula, datos, parámetros con vigencia) y totales. Montos, contexto y traza solo con payroll.results.view", False),
    # NOM-6 · NOM-7 · NOM-8 · Corridas en segundo plano, resultado por relación con la explicación de cada monto y recálculo retroactivo.
    ("NOM", 3, "get", "/payroll-runs", "payroll.periods.view", "NOM-8 · Corridas de cálculo de planilla del alcance (?filter[period_id], ?filter[status]) con su avance: total, calculadas, con error y pendientes", False),
    ("NOM", 3, "post", "/payroll-runs", "payroll.periods.calculate", "NOM-8 · Abrir una corrida en segundo plano (period_id, kind simulation|calculation|recalculation, employment_ids? u org_unit_id? para un cálculo parcial). Una simulación exige además payroll.periods.simulate; 409 period_closed si el periodo ya está aprobado o cerrado. Responde con la corrida en cola", False),
    ("NOM", 3, "get", "/payroll-runs/{id}", "payroll.periods.view", "NOM-8 · Estado y avance de una corrida (porcentaje, relaciones calculadas y con error, motivo si falló) y sus totales al terminar", False),
    ("NOM", 3, "post", "/payroll-runs/{id}/resume", "payroll.periods.calculate", "NOM-8 · Reanudar una corrida que falló o quedó a medias: calcula solo las relaciones que faltan, sin duplicar; 409 invalid_transition si ya terminó", False),
    ("NOM", 3, "post", "/payroll-runs/{id}/discard", "payroll.periods.calculate", "NOM-8 · Descartar una corrida que no se usará; 409 invalid_transition si está aprobada o cerrada", False),
    ("NOM", 3, "get", "/payroll-runs/{id}/employments", "payroll.periods.view", "NOM-8 · Resultado por relación de una corrida: estado (calculada, con error y su causa, excluida y su motivo) y totales (estos solo con payroll.results.view)", False),
    ("NOM", 3, "get", "/payroll-run-employments/{id}/lines", "payroll.results.view", "NOM-6 · Líneas de una relación en una corrida, cada una con su origen (cálculo o diferencia retroactiva) y su explicación en lenguaje claro (esta solo con payroll.results.trace.view)", False),
    ("NOM", 3, "get", "/payroll-run-lines/{id}/explanation", "payroll.results.trace.view", "NOM-6 · Cómo se calculó un monto: versión del concepto, fórmula, datos, conceptos e incidencias usados, parámetros con su vigencia y origen, redondeo, tramos por régimen o periodo de origen de una diferencia retroactiva", False),
    ("NOM", 3, "post", "/employments/{employment_id}/payroll-retroactive", "payroll.periods.calculate", "NOM-7 · Recalcular en sombra los periodos cerrados desde una fecha (from, to?, preview?, reason?) y dejar la diferencia por concepto como incidencia retroactiva en el periodo abierto del grupo, con su periodo de origen; el periodo cerrado no se modifica. preview=true solo muestra las diferencias", False),
    # NOM-10 · Micro y pequeña empresa: estado del régimen y cambio masivo con fecha efectiva.
    ("NOM", 3, "get", "/legal-entities/{id}/agrarian-preferential-workers", "payroll.agrarian_season_calls.view", "NOM-12 · RN-PE-AGR-09 · Extrabajadores de la razón social agraria con el mínimo de contrataciones que da el derecho preferencial (parámetro agr_preferencia_contrataciones), sin relación vigente al inicio de la temporada (season_starts_on), y fecha límite para convocarlos (agr_preferencia_convocatoria_dias); 422 si la empresa no está en el régimen agrario", False),
    ("NOM", 3, "get", "/legal-entities/{id}/small-business-status", "payroll.entity_annual_figures.view", "NOM-10 · Estado del régimen micro o pequeña empresa de la razón social a una fecha (as_of): acreditación, ventas en UIT de los últimos ejercicios contra el tope, alerta (exit_risk, permanence_due, permanence), fin de la permanencia y régimen que se propone a los nuevos ingresos", False),
    ("NOM", 3, "post", "/legal-entities/{id}/labor-regime-change", "org.legal_entities.update", "NOM-10 · Cambio masivo de régimen con fecha efectiva (labor_regime_code, effective_on, reason, accreditation_status?, registry_number?, registered_on?): nuevo tramo del régimen de la empresa y de cada relación vigente con otro régimen; devuelve cuántas cambiaron y las que no pudieron", False),
    # CPT-2 · Editor de conceptos: revisión del borrador, probador sobre una persona real y duplicado (RN-CPT-03).
    ("CPT", 3, "post", "/payroll-concepts/{id}/validate", "payroll.concepts.update", "CPT-2 · Revisar el borrador del concepto: fórmula y condición (sintaxis, referencias, ciclos con las bases), naturaleza en la proyección de quinta (RN-CPT-09) y sustento de afectaciones de un no remunerativo (RN-CPT-06); devuelve valid, errors, warnings y depends_on. 409 si no hay borrador", False),
    ("CPT", 3, "post", "/payroll-concepts/{id}/test", "payroll.concepts.test", "CPT-2 · Probador: calcula el concepto (su borrador, o la versión vigente) sobre una relación laboral real en un periodo (employment_id, from, to, variables?, incidents?) sin guardar nada; devuelve la línea del concepto con su traza, sus dependencias y errores. Montos y traza solo con payroll.results.view", False),
    ("CPT", 3, "post", "/payroll-concepts/{id}/duplicate", "payroll.concepts.create", "CPT-1 · Duplicar como concepto propio (code, name) con su fórmula, condición y afectaciones: la vía para cambiar la afectación legal de uno del paquete de país (RN-CPT-03)", False),
    ("CPT", 3, "put", "/payroll-concepts/{id}/accounting", "payroll.concepts.map", "CPT-4 · Reemplazar las reglas de contabilización desde una fecha (valid_from, rules: [{legal_entity_id?, cost_center_id?, worker_category?, debit_account_id, credit_account_id}]); exige una regla general; cierra las vigentes el día anterior", False),
    ("CPT", 3, "get", "/payroll-concept-bases", "payroll.concepts.view", "CPT-3 · Bases de cálculo del paquete de país a las que un concepto puede sumar (pensión, salud, quinta, CTS, gratificación, vacaciones, utilidades)", False),
    ("CPT", 3, "get", "/payroll-affectation-matrix", "payroll.concepts.view", "CPT-3 · Matriz conceptos × bases de cálculo a una fecha (as_of)", False),
    ("CPT", 3, "get", "/payroll-accounting-check", "payroll.concepts.view", "CPT-4 · Conceptos activos con efecto contable que aún no tienen cuentas para la empresa (legal_entity_id) a la fecha (as_of): el cierre los exige", False),
    ("CPT", 3, "get", "/accounting-accounts", "payroll.concepts.view", "CPT-4 · Cuentas contables de la planilla (opcional legal_entity_id: las comunes y las de esa empresa)", False),
    ("CPT", 3, "post", "/accounting-accounts", "payroll.accounting_accounts.update", "CPT-4 · Crear una cuenta contable (code, name, kind: expense, liability, asset u other; legal_entity_id? para una sola empresa)", False),
    ("CPT", 3, "patch", "/accounting-accounts/{id}", "payroll.accounting_accounts.update", "CPT-4 · Editar nombre o tipo de una cuenta contable", False),
    # PAR-1 a PAR-7 · Parámetros legales con vigencia (valores del país solo lectura para la organización), tablas por entidad y novedades.
    ("PAR", 3, "get", "/legal-parameters", "payroll.legal_parameters.view", "PAR-1 · Parámetros legales del país de la organización vigentes a ?as_of (por defecto hoy): valor, unidad, vigencia, norma, «por validar» y si la organización lo confirmó; ?filter[code]=&filter[regime]=&filter[pending]=1&q=", False),
    ("PAR", 3, "get", "/legal-parameters/{id}", "payroll.legal_parameters.view", "PAR-1 · Un parámetro con su historial de valores (cada vigencia con su norma), los valores propios de la organización, las confirmaciones y si admite valor propio (adjustable: mayor, menor o null)", False),
    ("PAR", 3, "post", "/legal-parameters/{id}/add-value", "payroll.legal_parameters.add_value", "RN-PAR-07 · Valor propio de la organización o de una empresa con vigencia (value, valid_from, reason, legal_entity_id?): solo donde la norma lo permite y solo más favorable que el legal (422); cierra el propio anterior e inserta (409 si ya hay uno desde esa fecha)", False),
    ("PAR", 3, "post", "/legal-parameters/{id}/confirm", "payroll.legal_parameters.confirm", "RN-PAR-03 · Confirmación expresa de un parámetro «por validar» antes de cerrar un periodo que lo usa (note?); 409 si ya está verificado, si no tiene valor o si ya se confirmó", False),
    ("PAR", 3, "get", "/pension-fund-rates", "payroll.legal_parameters.view", "PAR-2 · Tasas de cada AFP vigentes a ?as_of (aporte, comisión sobre flujo y mixta, prima de seguro, remuneración máxima asegurable, fuente); las AFP sin tabla del periodo salen con missing=true", False),
    ("PAR", 3, "get", "/fifth-category-scale", "payroll.legal_parameters.view", "PAR-3 · Escala progresiva, deducción en UIT, divisores, cortes y tasas de la renta de quinta vigentes a ?as_of, con su norma y lo que falta", False),
    ("PAR", 3, "get", "/payroll-regimes/{id}/parameters", "payroll.regimes.view", "PAR-5 · Parámetros del régimen a ?as_of: los requeridos por el paquete de país y los propios del régimen, con valor, origen (organización, país o AFP) y missing; can_calculate=false si falta un requerido", False),
    ("PAR", 3, "get", "/wage-tables", "payroll.wage_tables.view", "PAR-6 · Tablas salariales por convenio del paquete de país vigentes a ?as_of: lote de parámetros con la misma vigencia y norma, si venció sin tabla nueva (expired) y si la organización la verificó contra el acta", False),
    ("PAR", 3, "get", "/wage-tables/{id}", "payroll.wage_tables.view", "PAR-6 · Una tabla salarial con sus valores y los periodos cerrados que tocaría una vigencia retroactiva (reintegros propuestos, sin reabrir periodos)", False),
    ("PAR", 3, "post", "/wage-tables/{id}/verify", "payroll.wage_tables.verify", "RN-PAR-10 · La organización verifica la tabla contra el acta (acta_reference, note?); solo inserción, 409 si ya la verificó", False),
    ("PAR", 3, "get", "/legal-updates", "payroll.legal_parameters.view", "PAR-7 · Novedades normativas del país: parámetro, valor anterior y nuevo, vigencia, norma, origen y periodos que toca (abiertos: simular; cerrados: proponer planilla complementaria); ?filter[legal_entity_id]=&filter[regime]=&from=&to=", False),
    # PAR-2 · PAR-4 · Consola: actualizaciones normativas con doble revisión (ADR 0023) y tablas de las AFP por periodo.
    ("PAR", 3, "get", "/platform/legal-parameter-publications", "platform.country_packs.view", "PAR-4 · Actualizaciones normativas preparadas en la consola (?status=draft|in_review|published|rejected)", False),
    ("PAR", 3, "post", "/platform/legal-parameter-publications", "platform.country_packs.publish", "PAR-4 · Preparar una actualización normativa en borrador: country, title, summary?, legal_source y changes[] (code, regime?, name?, unit?, value o value_json, valid_from, valid_to?, legal_source?, verified?)", False),
    ("PAR", 3, "get", "/platform/legal-parameter-publications/{id}", "platform.country_packs.view", "PAR-4 · Detalle de una actualización normativa con sus cambios y las acciones permitidas", False),
    ("PAR", 3, "patch", "/platform/legal-parameter-publications/{id}", "platform.country_packs.publish", "PAR-4 · Corregir una actualización en borrador o devuelta (vuelve a borrador); 409 si ya está en revisión o publicada", False),
    ("PAR", 3, "post", "/platform/legal-parameter-publications/{id}/submit", "platform.country_packs.publish", "PAR-4 · Enviar a revisión", False),
    ("PAR", 3, "post", "/platform/legal-parameter-publications/{id}/publish", "platform.country_packs.publish", "PAR-4 · Publicar (otra persona distinta de quien la preparó, 409 same_reviewer): inserta cada vigencia y cierra la anterior, registra la novedad y avisa a las organizaciones del país; si un cambio choca con la historia no se publica nada (422)", False),
    ("PAR", 3, "post", "/platform/legal-parameter-publications/{id}/reject", "platform.country_packs.publish", "PAR-4 · Devolver con observación (note)", False),
    ("PAR", 3, "get", "/platform/pension-fund-rates", "platform.country_packs.view", "PAR-2 · Tablas de las AFP vigentes a ?as_of por país (?country=PE)", False),
    ("PAR", 3, "post", "/platform/pension-fund-rates", "platform.country_packs.publish", "PAR-2 · Cargar la tabla de una AFP para un periodo (fund_code, valid_from, tasas, max_insurable_remuneration, source): inserta la vigencia y cierra la anterior; 422 si ya hay una desde esa fecha", False),
    ("PAR", 3, "post", "/platform/pension-fund-rates/import", "platform.country_packs.publish", "PAR-2 · Cargar tablas de AFP por archivo CSV (fund_code, valid_from, contribution_rate, commission_flow_rate, commission_mixed_rate, insurance_premium_rate, max_insurable_remuneration, source); todo o nada", False),
    # ACT-1 · ACT-2 · ACT-3 · Acciones de vuelta a disponible, historial, pestaña Activos de la ficha y Mis activos con el acta.
    ("ACT", 7, "post", "/assets/{id}/release", "assets.assets.update", "ACT-1 · ME-34 · Fin del mantenimiento: el activo vuelve a disponible; 409 invalid_transition", False),
    ("ACT", 7, "post", "/assets/{id}/recover", "assets.assets.update", "ACT-1 · ME-34 · Activo perdido que aparece: vuelve a disponible con motivo; 409 invalid_transition", False),
    ("ACT", 7, "get", "/assets/{id}/history", "assets.assets.view", "ACT-3 · Historial del activo: asignaciones (quién, desde, hasta, estado de entrega y devolución, firmas) y cambios de estado", False),
    ("ACT", 7, "get", "/employments/{employment_id}/assets", "assets.assets.view", "ACT-3 · Pestaña Activos de la ficha: asignados y devueltos, con el acta pendiente de firma", False),
    ("ACT", 7, "get", "/me/assets", "assets.ppe_deliveries.sign", "ACT-2 · Mis activos asignados y las actas por firmar", False),
    ("ACT", 7, "post", "/me/asset-assignments/{id}/sign", "assets.ppe_deliveries.sign", "ACT-2 · RN-ACT-03 · Firmar el acta de entrega o devolución (kind, full_name) con firma electrónica simple y evidencia; 409 si ya se firmó", False),
    # ACT-4 · Catálogo de EPP y uniformes (vida útil, escala de tallas, norma) y kit por puesto o sede.
    ("ACT", 7, "get", "/ppe-items", "assets.ppe_deliveries.view", "ACT-4 · Catálogo de EPP y uniformes (filtro kind)", False),
    ("ACT", 7, "post", "/ppe-items", "assets.assets.create", "ACT-4 · Crear un elemento de EPP o uniforme (code, name, kind, size_scale, useful_life_days, standard_reference)", False),
    ("ACT", 7, "get", "/ppe-items/{id}", "assets.ppe_deliveries.view", "ACT-4 · Ver un elemento de EPP o uniforme", False),
    ("ACT", 7, "patch", "/ppe-items/{id}", "assets.assets.update", "ACT-4 · Actualizar un elemento de EPP o uniforme", False),
    ("ACT", 7, "get", "/ppe-requirements", "assets.ppe_deliveries.view", "ACT-4 · Matriz de EPP por puesto y sede (filtros job_profile_id, site_id)", False),
    ("ACT", 7, "post", "/ppe-requirements", "assets.assets.create", "ACT-4 · Agregar un elemento al kit de un puesto o sede (ppe_item_id, job_profile_id o site_id, quantity, renewal_days)", False),
    ("ACT", 7, "patch", "/ppe-requirements/{id}", "assets.assets.update", "ACT-4 · Cambiar cantidad o reposición de un elemento del kit", False),
    ("ACT", 7, "delete", "/ppe-requirements/{id}", "assets.assets.update", "ACT-4 · Quitar un elemento del kit (las entregas ya hechas no cambian)", False),
    # ACT-5 · ACT-6 · Vencimientos, mis entregas, tallas y pedido de uniformes.
    ("ACT", 7, "get", "/ppe-expiring", "assets.ppe_deliveries.view", "ACT-5 · RN-ACT-06 · EPP por vencer dentro de within_days (por defecto el parámetro activos.aviso_reposicion_epp_dias), por sede o colaborador", False),
    ("ACT", 7, "get", "/me/ppe-deliveries", "assets.ppe_deliveries.sign", "ACT-5 · Mis entregas de EPP y las que debo firmar", False),
    ("ACT", 7, "get", "/uniform-orders", "assets.ppe_deliveries.create", "ACT-6 · Pedido consolidado de uniformes por prenda y talla (as_of, due_by, site_id, legal_entity_id) con próxima dotación", False),
    ("ACT", 7, "get", "/employments/{employment_id}/sizes", "assets.ppe_deliveries.view", "ACT-6 · Tallas registradas del colaborador por escala", False),
    ("ACT", 7, "get", "/me/sizes", "assets.ppe_deliveries.sign", "ACT-6 · Mis tallas", False),
    ("ACT", 7, "put", "/me/sizes", "assets.ppe_deliveries.sign", "ACT-6 · Registrar o cambiar mis tallas (sizes: scale, value)", False),
    # GAS-2 · Categorías de gasto (las ve quien registra gastos); archivar y restaurar son acciones.
    ("GAS", 7, "get", "/expense-categories", "expenses.reports.create", "GAS-2 · Categorías de gasto con comprobante obligatorio, viático y cuenta contable (include_archived)", False),
    ("GAS", 7, "post", "/expense-categories", "expenses.policies.create", "GAS-2 · Crear una categoría (code, name, requires_receipt, is_per_diem, accounting_account_id); 409 duplicate_code", False),
    ("GAS", 7, "get", "/expense-categories/{id}", "expenses.policies.view", "GAS-2 · Ver una categoría de gasto", False),
    ("GAS", 7, "patch", "/expense-categories/{id}", "expenses.policies.update", "GAS-2 · Actualizar una categoría de gasto; 409 duplicate_code", False),
    ("GAS", 7, "post", "/expense-categories/{id}/archive", "expenses.policies.archive", "GAS-2 · Archivar una categoría; 409 invalid_transition si ya está archivada", False),
    ("GAS", 7, "post", "/expense-categories/{id}/restore", "expenses.policies.archive", "GAS-2 · Restaurar una categoría archivada; 409 invalid_transition si está activa", False),
    # GAS-1 · Gastos del informe con comprobante (foto, PDF o XML); conversión, tope, exceso y duplicados los calcula el servidor.
    ("GAS", 7, "post", "/expense-reports/{id}/items", "expenses.reports.update", "GAS-1 · Agregar un gasto (expense_category_id, expense_date, amount, merchant, merchant_tax_id, receipt_kind, receipt_series, receipt_number, justification, late_exception, cost_center_id); 409 si el informe ya se envió", False),
    ("GAS", 7, "patch", "/expense-reports/{id}/items/{item_id}", "expenses.reports.update", "GAS-1 · Corregir un gasto del informe en borrador u observado; 409 si ya se envió", False),
    ("GAS", 7, "delete", "/expense-reports/{id}/items/{item_id}", "expenses.reports.update", "GAS-1 · Quitar un gasto del informe en borrador u observado; 409 si ya se envió", False),
    ("GAS", 7, "post", "/expense-reports/{id}/items/{item_id}/receipt", "expenses.reports.update", "GAS-1 · Adjuntar la foto o el archivo del comprobante (multipart file); 409 si ya se envió", False),
    ("GAS", 7, "get", "/expense-reports/{id}/items/{item_id}/receipt", "expenses.reports.view", "GAS-1 · Descargar el comprobante de un gasto (queda en el registro de descargas)", False),
    # GAS-3 · Devolución para corrección, aprobación de finanzas con canal de pago y anulación del propio borrador.
    ("GAS", 7, "post", "/expense-reports/{id}/observe", "expenses.reports.reject", "GAS-3 · ME-32 · Devolver el informe para corrección (reason) desde el jefe o finanzas; 409 invalid_transition o self_approval", False),
    ("GAS", 7, "post", "/expense-reports/{id}/finance-approve", "expenses.reports.review", "GAS-3 · RN-GAS-03 · RN-GAS-09 · Aprobación de finanzas (payment_channel treasury|payroll, confirm_duplicates); 409 duplicates_unresolved, self_approval o invalid_transition", False),
    ("GAS", 7, "post", "/expense-reports/{id}/cancel", "expenses.reports.update", "GAS-1 · Anular el propio informe en borrador u observado; 409 invalid_transition", False),
    # GAS-4 · GAS-5 · Monto sugerido, entrega, autorización de descuento y cierre del anticipo.
    ("GAS", 7, "post", "/travel-advances/simulate", "expenses.advances.create", "GAS-4 · Monto sugerido por la política para el viaje (starts_on, ends_on, destination_zone): días, topes de viático por día y por viaje y referencia legal diaria «por validar»; no crea nada", False),
    ("GAS", 7, "post", "/travel-advances/{id}/deliver", "expenses.advances.mark_paid", "GAS-4 · ME-33 · Entregar el anticipo aprobado (paid_on): queda como saldo por rendir con su plazo; 409 invalid_transition", False),
    ("GAS", 7, "post", "/travel-advances/{id}/authorize-deduction", "expenses.advances.settle", "GAS-5 · RN-GAS-06 · El trabajador autoriza descontar por planilla el saldo por devolver; 409 invalid_transition", False),
    ("GAS", 7, "post", "/travel-advances/{id}/close", "expenses.advances.mark_paid", "GAS-5 · ME-33 · Cerrar el anticipo rendido con el saldo resuelto (resolution returned|deducted|reimbursed|none); 409 invalid_transition, deduction_not_authorized o reimbursement_pending", False),
    # GAS-6 · Lote de reembolso (sobre el lote de pagos, tipo expense) y asiento contable por centro de costo.
    ("GAS", 7, "get", "/expense-payment-batches", "expenses.reports.mark_paid", "GAS-6 · Lotes de reembolso de gastos (filtros status, legal_entity_id)", False),
    ("GAS", 7, "post", "/expense-payment-batches", "expenses.reports.mark_paid", "GAS-6 · Generar los lotes de reembolso de los informes aprobados por finanzas con pago por tesorería (legal_entity_id, payment_date, report_ids), por banco y moneda; 409 nothing_to_pay", False),
    ("GAS", 7, "get", "/expense-payment-batches/{id}", "expenses.reports.mark_paid", "GAS-6 · Ver el lote de reembolso con sus abonos e informes", False),
    ("GAS", 7, "post", "/expense-payment-batches/{id}/generate", "expenses.reports.mark_paid", "GAS-6 · Generar el archivo bancario del lote con los formatos configurados; 409 invalid_transition", False),
    ("GAS", 7, "get", "/expense-payment-batches/{id}/file", "expenses.reports.mark_paid", "GAS-6 · Descargar el archivo bancario del lote; 409 si no se generó", False),
    ("GAS", 7, "post", "/expense-payment-batches/{id}/confirm", "expenses.reports.mark_paid", "GAS-6 · Confirmar el lote (external_reference, payment_date, rejected): los informes abonados pasan a pagado; idempotente con la misma referencia", False),
    ("GAS", 7, "post", "/expense-payment-batches/{id}/cancel", "expenses.reports.mark_paid", "GAS-6 · Anular el lote: sus informes quedan libres para otro lote; 409 invalid_transition", False),
    ("GAS", 7, "post", "/expense-accounting-entries", "expenses.reports.review", "GAS-6 · Asiento de los informes aprobados del mes (legal_entity_id, period_code AAAA-MM) por cuenta de la categoría y centro de costo, contra la cuenta por pagar al personal; se exporta con /journal-entries/{id}/export; 409 nothing_to_account", False),
]

TYPES = {
    "s": {"type": "string"}, "i": {"type": "integer"}, "n": {"type": "number"},
    "b": {"type": "boolean"}, "d": {"type": "string", "format": "date"},
    "dt": {"type": "string", "format": "date-time"}, "id": {"type": "string", "description": "Identificador opaco"},
    "j": {"type": "object", "additionalProperties": True},
    "a": {"type": "array", "items": {"type": "string"}},
    "ao": {"type": "array", "items": {"type": "object", "additionalProperties": True}},
}
# Operaciones de EXTRA que crean un registro: responden 201 en lugar de 200.
# Rutas extra que son transiciones de estado (responden 409 invalid_transition).
STATE_ACTIONS = {('post', '/offers/{id}/revise'), ('post', '/certificates/{id}/revoke'), ('post', '/training-sessions/{id}/hold'), ('post', '/training-plans/{id}/items/{item_id}/cancel'), ('post', '/payroll-payment-batches/{id}/fetch-results'), ('post', '/payroll-payment-batches/{id}/cancel'), ('post', '/contracts/{id}/register-signature'), ('post', '/reviews/{id}/cancel'), ('post', '/certificate-requests/{id}/reject'), ('post', '/platform/legal-parameter-publications/{id}/publish'), ('post', '/compensation-cycles/{id}/send-to-finance'), ('post', '/employments/{employment_id}/bank-accounts/{id}/approve'), ('post', '/training-sessions/{id}/cancel'), ('post', '/privacy/data-banks/{id}/cancel'), ('post', '/expense-payment-batches/{id}/cancel'), ('post', '/onboarding-processes/{id}/checkpoints/{checkpoint_id}/hold'), ('post', '/announcements/{id}/revise'), ('post', '/absence-subsidies/{id}/approve'), ('post', '/company-values/{id}/activate'), ('post', '/onboarding-processes/{id}/confirm-hire'), ('post', '/whatsapp/contacts/{id}/revoke'), ('post', '/sst/inspections/{id}/complete'), ('post', '/review-cycles/{id}/calibration-sessions'), ('post', '/onboarding-processes/{id}/tasks/{task_id}/skip'), ('post', '/platform/feature-flags/{id}/restore'), ('post', '/whatsapp/conversations/{id}/close'), ('post', '/sst/incidents/{id}/dismiss'), ('post', '/development-plans/{id}/actions/{action_id}/drop'), ('post', '/employments/{employment_id}/dependents/{id}/deregister'), ('post', '/review-cycle-participants/{id}/feedback-meeting'), ('post', '/employments/{employment_id}/bank-accounts/{id}/cancel'), ('post', '/review-cycle-participants/{id}/include'), ('post', '/absence-subsidies/{id}/observe'), ('put', '/absences/{id}/medical-certificate'), ('post', '/offboarding-processes/{id}/tasks/{task_id}/complete'), ('post', '/personnel-actions/{id}/correct'), ('post', '/compensation-cycles/{id}/return'), ('post', '/privacy/retention-policies/{id}/retire'), ('post', '/vacation-schedule-lines/{id}/confirm'), ('post', '/calibration-sessions/{id}/adjustments'), ('post', '/sst/programs/{id}/approve'), ('post', '/settlements/{id}/return'), ('post', '/me/privacy/consents/{id}/revoke'), ('post', '/platform/web-comments/{id}/approve'), ('post', '/public/careers/applications/{token}/withdraw'), ('post', '/sst/risk-matrices/{id}/approve'), ('post', '/sst/corrective-actions/{id}/discard'), ('post', '/attendance-corrections/{id}/approve'), ('post', '/expense-payment-batches/{id}/generate'), ('post', '/probation-reviews/{id}/cancel'), ('post', '/me/signature-requests/{id}/decline'), ('post', '/remote-work-agreements/{id}/end'), ('put', '/compensation-cycles/{id}/budgets'), ('post', '/contracts/{id}/void'), ('post', '/recognition-comments/{id}/hide'), ('post', '/push-devices/{id}/revoke'), ('post', '/remote-work-agreements/{id}/issue'), ('post', '/shift-swap-requests/{id}/decline'), ('post', '/compliance/sunafil-notices/{id}/prepare'), ('post', '/probation-reviews/{id}/submit'), ('post', '/shift-swap-requests/{id}/cancel'), ('post', '/documents/{id}/approve'), ('post', '/cost-centers/{id}/reopen'), ('post', '/review-cycle-participants/{id}/exclude'), ('post', '/document-requests/{id}/cancel'), ('post', '/employments/{employment_id}/insurance-coverages/{id}/end'), ('post', '/platform/feature-flags/{id}/archive'), ('post', '/vacation-policies'), ('post', '/headcount-scenarios/{id}/return'), ('post', '/one-on-one-series/{id}/close'), ('post', '/development-plans/{id}/cancel'), ('post', '/payroll-run-anomalies/{id}/dismiss'), ('post', '/interviews/{id}/no-show'), ('post', '/surveys/{id}/publish'), ('post', '/assets/{id}/recover'), ('post', '/goal-cycles/{id}/activate'), ('post', '/notification-deliveries/{id}/clear-bounce'), ('post', '/compensation-cycles/{id}/launch'), ('post', '/declaration-files/{id}/accept'), ('post', '/sst/checklist-templates/{id}/archive'), ('post', '/document-templates/{id}/generate'), ('post', '/time-punches/{id}/correct'), ('post', '/platform/subscriptions/{id}/convert'), ('post', '/onboarding-processes/{id}/resend-invitation'), ('post', '/sst/trainings/{id}/hold'), ('post', '/contractor-engagements/{id}/cancel'), ('post', '/payroll-incidents/{id}/reject'), ('post', '/tickets/{id}/messages'), ('post', '/loans/{id}/refinance'), ('post', '/calibration-sessions/{id}/close'), ('post', '/absences/{id}/register'), ('post', '/remote-work-agreements/{id}/reject'), ('post', '/contractor-payment-batches/{id}/confirm'), ('post', '/applications/{id}/start-review'), ('post', '/privacy/legal-holds/{id}/release'), ('post', '/cost-centers/{id}/close'), ('post', '/contractor-engagements/{id}/end'), ('post', '/vacation-policies/{id}/archive'), ('post', '/review-cycles/{id}/publish'), ('post', '/sst/incidents/{id}/define-measures'), ('post', '/privacy/consents/{id}/revoke'), ('post', '/health-providers'), ('post', '/tickets/{id}/rate'), ('post', '/pay-equity-reports/{id}/finalize'), ('post', '/message-channels/email/verify'), ('post', '/people/{id}/addresses'), ('post', '/privacy/impact-assessments/{id}/reject'), ('post', '/payslips/{id}/deliver-printed'), ('post', '/privacy/data-banks/{id}/register'), ('post', '/sst/corrective-actions/{id}/execute'), ('post', '/review-cycles/{id}/participants'), ('post', '/objectives/{id}/approve'), ('post', '/people/{id}/emergency-contacts'), ('post', '/platform/web-popups/{id}/activate'), ('post', '/contractor-invoices/{id}/void'), ('post', '/payroll-parallel-comparisons/{id}/mark-ready'), ('post', '/review-cycles/{id}/populate'), ('post', '/reviews/{id}/start'), ('patch', '/platform/legal-parameter-publications/{id}'), ('post', '/scorecard-templates/{id}/retire'), ('post', '/absence-subsidies/{id}/file'), ('post', '/reviews/{id}/reopen'), ('post', '/review-cycles/{id}/remind'), ('post', '/me/salary-policy-communications/{id}/acknowledge'), ('post', '/sst/trainings/{id}/cancel'), ('post', '/competencies/{id}/restore'), ('post', '/public/interview-invitations/{token}/reschedule-request'), ('post', '/contractor-payment-batches/{id}/generate'), ('post', '/platform/notices/{id}/cancel'), ('post', '/contracts/{id}/renew'), ('post', '/positions/{id}/reject'), ('post', '/org-unit-types'), ('post', '/platform/legal-parameter-publications/{id}/submit'), ('post', '/catalogs/{code}/items'), ('post', '/announcements/{id}/return'), ('post', '/employments/{employment_id}/pension-affiliations'), ('post', '/tickets/{id}/move'), ('post', '/sst/corrective-actions/{id}/reject-verification'), ('post', '/document-categories/{id}/archive'), ('post', '/onboarding-processes/{id}/pause'), ('post', '/payroll-runs/{id}/discard'), ('patch', '/pay-equity-report-lines/{id}'), ('post', '/company-events/{id}/register'), ('post', '/branding/domains/{id}/make-primary'), ('post', '/training-sessions/{id}/evidence'), ('post', '/contract-renewal-batches/{id}/cancel'), ('post', '/branding/domains/{id}/verify'), ('post', '/personnel-actions/{id}/cancel'), ('post', '/headcount-scenarios/{id}/archive'), ('post', '/compensation-cycles/{id}/close-proposals'), ('post', '/enrollments/{id}/cancel'), ('post', '/sst/inspections/{id}/cancel'), ('post', '/review-cycle-participants/{id}/reviewers'), ('post', '/contractor-withholding-suspensions/{id}/revoke'), ('post', '/onboarding-processes/{id}/preboarding/documents/{document_id}/review'), ('post', '/me/payslips/{id}/acknowledge'), ('post', '/setup-checklist/{code}/reopen'), ('post', '/sst/committee-members/{id}/declare-vacancy'), ('post', '/me/signature-requests/{id}/code'), ('post', '/expense-categories/{id}/restore'), ('post', '/probation-reviews/{id}/decide'), ('post', '/platform/backup-restores/{id}/cancel'), ('post', '/privacy/subject-requests/{id}/admit'), ('post', '/tasks/{id}/start'), ('post', '/contract-addenda/{id}/issue'), ('post', '/insurance-policies'), ('post', '/review-cycles/{id}/cancel'), ('post', '/payroll-incidents/{id}/approve'), ('post', '/profit-sharing-distributions/{id}/approve'), ('post', '/offers/{id}/return'), ('post', '/payroll-payment-batches/{id}/generate'), ('post', '/attendance-unmatched-punches/{id}/resolve'), ('post', '/employments/{employment_id}/cost-distributions'), ('post', '/grievances/{id}/authority-communications/{communication_id}/register'), ('post', '/platform/web-leads/{id}/reopen'), ('post', '/platform/web-popups/{id}/pause'), ('post', '/recognition-badges/{id}/activate'), ('post', '/vacation-schedule-lines/{id}/withdraw'), ('post', '/declaration-files/{id}/observe'), ('post', '/me/signature-requests/{id}/view'), ('post', '/contracts/{id}/submit'), ('post', '/employments/{id}/cancel'), ('post', '/salary-bands/{id}/archive'), ('post', '/me/signature-requests/{id}/sign'), ('post', '/payroll-periods/{id}/reopen-calculation'), ('post', '/payroll-periods/{id}/reopen-incidents'), ('post', '/travel-advances/{id}/authorize-deduction'), ('post', '/payroll-periods/{id}/client-approval'), ('post', '/employment-skills/{id}/validate'), ('post', '/skills/{id}/restore'), ('post', '/offers/{id}/hire'), ('post', '/payroll-payment-batches/{id}/request-transmission'), ('post', '/sst/corrective-actions/{id}/verify'), ('post', '/contract-renewal-batches/{id}/send'), ('post', '/setup-checklist/{code}/skip'), ('post', '/reviews/{id}/reject-nomination'), ('post', '/goal-cycles/{id}/close'), ('post', '/sst/elections/{id}/votes'), ('post', '/compensation-cycles/{id}/approve'), ('post', '/one-on-one-items/{id}/drop'), ('post', '/employments/{employment_id}/life-insurance-declarations'), ('patch', '/headcount-budgets/{id}'), ('post', '/sst/programs/{id}/activities'), ('patch', '/action-plans/{id}/items/{item_id}'), ('post', '/attendance-periods/{period}/close'), ('post', '/platform/invoices/{id}/void'), ('post', '/me/asset-assignments/{id}/sign'), ('post', '/certificate-requests/{id}/issue'), ('post', '/sst/medical-exams/{id}/record'), ('post', '/expense-categories/{id}/archive'), ('post', '/me/enrollments/{id}/start'), ('post', '/ai/drafts/{id}/regenerate'), ('post', '/vacation-policies/{id}/restore'), ('post', '/absences/{id}/attachments'), ('post', '/sst/program-activities/{id}/complete'), ('post', '/onboarding-templates/{id}/new-version'), ('post', '/public/offer-responses/{token}/accept'), ('post', '/compensation-cycles/{id}/apply'), ('post', '/employments/{employment_id}/bank-accounts'), ('post', '/documents/{id}/reject'), ('post', '/declaration-files/{id}/register-payment'), ('post', '/settlements/{id}/submit'), ('post', '/rating-scales/{id}/archive'), ('post', '/sst/elections/{id}/candidates'), ('post', '/platform/tenants/{id}/block'), ('post', '/expense-reports/{id}/cancel'), ('post', '/surveys/{id}/archive'), ('post', '/settlements/{id}/deliver-documents'), ('post', '/position-requests'), ('post', '/headcount-scenarios/{id}/submit'), ('post', '/attendance-corrections/{id}/reject'), ('post', '/succession-plans/{id}/mark-reviewed'), ('post', '/action-plans/{id}/cancel'), ('post', '/vacation-agreements/{id}/register-signature'), ('post', '/job-requisitions/{id}/cancel'), ('post', '/announcements/{id}/approve'), ('post', '/company-events/{id}/cancel-registration'), ('post', '/assets/{id}/release'), ('delete', '/documents/{id}'), ('post', '/me/whatsapp/unlink'), ('post', '/platform/web-testimonials/{id}/publish'), ('post', '/payroll-payment-batches/{id}/confirm'), ('post', '/privacy/processors/{id}/end'), ('post', '/vacation-agreements/{id}/cancel'), ('post', '/positions/{id}/open-recruitment'), ('post', '/employments/{employment_id}/health-regimes'), ('post', '/vacation-agreements/{id}/issue'), ('post', '/potential-questionnaires/{id}/archive'), ('patch', '/team-announcements/{id}'), ('post', '/me/development-plans/{id}/agree'), ('post', '/public/newsletter-subscriptions/{token}/confirm'), ('post', '/one-on-one-items/{id}/complete'), ('post', '/platform/web-leads/{id}/contact'), ('post', '/platform/tenants/{id}/activate'), ('post', '/objectives/{id}/return'), ('post', '/recognition-badges/{id}/deactivate'), ('post', '/contracts/{id}/decline-signature'), ('post', '/platform/web-comments/{id}/reject'), ('post', '/objectives/{id}/check-ins'), ('post', '/legal-parameters/{id}/confirm'), ('post', '/succession-plans/{id}/candidates/{candidate_id}/disclose'), ('post', '/me/disciplinary-cases/{id}/defense'), ('post', '/work-schedules/{id}/restore'), ('post', '/expense-reports/{id}/observe'), ('post', '/review-templates/{id}/archive'), ('post', '/position-requests/{id}/cancel'), ('post', '/platform/web-leads/{id}/qualify'), ('post', '/objectives/{id}/submit'), ('post', '/cts-deposits/{id}/deposit'), ('post', '/privacy/consent-texts/{id}/publish'), ('post', '/objectives/{id}/change-target'), ('post', '/ai/drafts/{id}/discard'), ('post', '/accounting-entries/{id}/reverse'), ('post', '/onboarding-processes/{id}/preboarding/review'), ('post', '/announcements/{id}/acknowledge'), ('post', '/objectives/{id}/mark-at-risk'), ('post', '/settlements/{id}/documents'), ('patch', '/personnel-actions/{id}'), ('post', '/privacy/impact-assessments/{id}/approve'), ('post', '/remote-work-agreements/{id}/approve'), ('post', '/platform/legal-parameter-publications/{id}/reject'), ('post', '/contract-addenda/{id}/register-signature'), ('post', '/platform/subscriptions/{id}/cancel'), ('post', '/vacation-schedules/{id}/close'), ('post', '/payroll-periods/{id}/close-incidents'), ('post', '/sst/incidents/{id}/investigate'), ('post', '/partner-access/{id}/revoke'), ('post', '/me/calendar-links/{id}/revoke'), ('post', '/remote-work-agreements/{id}/register-signature'), ('post', '/travel-advances/{id}/deliver'), ('post', '/employments/{employment_id}/insurance-coverages'), ('post', '/preboarding/{token}/submit'), ('post', '/platform/health/outbox-events/{id}/retry'), ('post', '/scorecard-templates/{id}/publish'), ('post', '/sst/inspections/{id}/findings'), ('post', '/public/interview-invitations/{token}/confirm'), ('post', '/course-assignment-rules/{id}/deactivate'), ('post', '/disciplinary-cases/{id}/archive'), ('post', '/platform/web-complaints/{id}/review'), ('post', '/expense-payment-batches/{id}/confirm'), ('post', '/job-requisitions/{id}/return'), ('post', '/succession-plans/{id}/candidates/{candidate_id}/remove'), ('post', '/position-requests/{id}/submit'), ('post', '/feedback-requests/{id}/decline'), ('post', '/review-templates/{id}/publish'), ('post', '/document-requests/{id}/submit'), ('post', '/headcount-scenarios/{id}/approve'), ('post', '/visual-flows/{id}/publish'), ('post', '/privacy/subject-requests/{id}/close'), ('post', '/headcount-budgets'), ('post', '/travel-advances/{id}/close'), ('post', '/absence-subsidies/{id}/reimburse'), ('patch', '/contractor-engagements/{id}'), ('post', '/me/attendance/selfie-consent/revoke'), ('post', '/profit-sharing-distributions/{id}/calculate'), ('post', '/contractor-payment-batches/{id}/cancel'), ('post', '/contractors/{id}/engagements'), ('post', '/expense-reports/{id}/finance-approve'), ('post', '/absence-subsidies/{id}/reject'), ('post', '/surveys/{id}/schedule'), ('post', '/privacy/retention-runs/{id}/approve'), ('post', '/employment-skills/{id}/reject'), ('post', '/support-access/grants/{id}/revoke'), ('post', '/alerts/{id}/assign'), ('post', '/public/offer-responses/{token}/decline'), ('post', '/contract-addenda/{id}/cancel'), ('post', '/vacation-requests/{id}/register'), ('post', '/payroll-parallel-comparisons/{id}/reopen'), ('post', '/offers/{id}/review'), ('post', '/course-assignment-rules/{id}/apply'), ('post', '/salary-policies/{id}/publish'), ('post', '/notification-templates/{id}/request-approval'), ('post', '/disciplinary-cases/{id}/notify-measure'), ('post', '/privacy/officers/{id}/end'), ('post', '/objectives/{id}/cancel'), ('post', '/catalogs'), ('post', '/shifts/{id}/restore'), ('post', '/vacation-schedule-lines/{id}/decline'), ('post', '/attendance-periods/{period}/reopen'), ('post', '/announcements/{id}/submit'), ('post', '/shift-patterns/{id}/restore'), ('post', '/platform/invoices/{id}/payments'), ('post', '/shift-swap-requests/{id}/accept'), ('post', '/payroll-runs/{id}/resume'), ('post', '/platform/tenants/{id}/modules/{code}/deactivate'), ('post', '/offboarding-processes/{id}/tasks/{task_id}/skip'), ('post', '/contractor-engagements/{id}/renew'), ('post', '/employments/{employment_id}/personnel-actions/propose'), ('post', '/onboarding-processes/{id}/tasks/{task_id}/complete'), ('post', '/platform/web-popups/{id}/archive'), ('post', '/review-cycle-participants/{id}/acknowledge'), ('post', '/sst/incidents/{id}/classify'), ('post', '/contracts/{id}/return'), ('post', '/company-events/{id}/cancel'), ('post', '/contractor-engagements/{id}/activate'), ('post', '/platform/backup-restores/{id}/approve'), ('patch', '/salary-policies/{id}'), ('post', '/compensation-cycles/{id}/cancel'), ('post', '/company-values/{id}/deactivate'), ('post', '/loans/{id}/prepay'), ('post', '/contracts/{id}/terminate'), ('post', '/platform/tenants/{id}/modules/{code}/activate'), ('post', '/platform/web-testimonials/{id}/archive'), ('post', '/reviews/{id}/submit'), ('post', '/privacy/impact-assessments/{id}/new-version'), ('post', '/sst/incidents/{id}/close'), ('post', '/announcements/{id}/remind'), ('post', '/talent-reviews/{id}/start'), ('post', '/payroll-payment-batches/{id}/approve-transmission'), ('post', '/payroll-run-anomalies/{id}/review'), ('post', '/sst/medical-exams/{id}/cancel'), ('post', '/scorecard-templates/{id}/new-version'), ('post', '/me/benefit-enrollments/{id}/cancel'), ('post', '/positions/{id}/cancel-recruitment'), ('post', '/attendance-corrections/{id}/cancel'), ('post', '/action-plans/{id}/activate'), ('post', '/vacation-schedules/{id}/reopen'), ('post', '/headcount-scenarios/{id}/apply'), ('post', '/privacy/subject-requests/{id}/verify-identity'), ('post', '/attendance-unmatched-punches/{id}/discard'), ('post', '/platform/invoices/{id}/issue'), ('post', '/attendance-crews/{id}/members/{member_id}/end'), ('post', '/payroll-parallel-differences/{id}/explain'), ('post', '/wage-tables/{id}/verify'), ('post', '/ai/drafts/{id}/accept'), ('post', '/sst/corrective-actions/{id}/start'), ('post', '/benefits/{id}/restore'), ('post', '/grievances/{id}/protection-measures/{measure_id}/implement'), ('post', '/onboarding-processes/{id}/resume'), ('post', '/reviews/{id}/approve-nomination'), ('post', '/privacy/impact-assessments/{id}/submit'), ('post', '/employments/{employment_id}/bank-accounts/{id}/reject'), ('post', '/document-categories/{id}/restore'), ('post', '/contracts/{id}/approve'), ('post', '/employments/{employment_id}/personnel-actions'), ('post', '/career-paths/{id}/restore')}
CONFLICTS = {('post', '/platform/health/failed-jobs/{id}/retry'), ('post', '/projects/{id}/members'), ('post', '/public/articles/{slug}/comments'), ('post', '/expense-reports/{id}/items'), ('post', '/settlements/simulate'), ('post', '/development-plans/{id}/actions'), ('post', '/me/skills'), ('post', '/payroll-groups'), ('patch', '/objectives/{id}/key-results/{key_result_id}'), ('post', '/health-providers'), ('post', '/legal-parameters/{id}/add-value'), ('post', '/ai/summaries/surveys/{survey_id}/comments'), ('patch', '/training-plans/{id}/items/{item_id}'), ('post', '/privacy/people/{person_id}/anonymize'), ('post', '/review-templates/{id}/new-version'), ('post', '/privacy/retention-policies/{id}/simulate'), ('post', '/public/chat/messages'), ('patch', '/succession-plans/{id}/candidates/{candidate_id}'), ('post', '/legal-entities/{id}/labor-regime-change'), ('post', '/platform/backups/{id}/restores'), ('delete', '/branding/domains/{id}'), ('patch', '/headcount-scenario-lines/{id}'), ('post', '/development-plans/{id}/actions/{action_id}/progress'), ('post', '/employments/{employment_id}/personnel-actions/propose'), ('post', '/branding/domains'), ('patch', '/sst/incidents/{id}/investigation'), ('post', '/payslips/bulk-download'), ('post', '/preboarding/{token}/documents/{code}'), ('post', '/sst/risk-matrices/{id}/new-version'), ('get', '/surveys/{id}/access-codes'), ('delete', '/expense-reports/{id}/items/{item_id}'), ('patch', '/rating-scales/{id}'), ('get', '/analytics/turnover-risk'), ('patch', '/disciplinary-fault-types/{id}'), ('post', '/sst/inspection-findings/{id}/corrective-action'), ('post', '/payroll-periods/{id}/payment-batches'), ('post', '/accounting-accounts'), ('post', '/recognitions/{id}/reactions'), ('post', '/public/surveys/{code}/responses'), ('post', '/disciplinary-fault-types'), ('post', '/sst/medical-exams/{id}/file'), ('patch', '/privacy/consent-texts/{id}'), ('post', '/succession-plans/{id}/candidates'), ('get', '/contractor-invoices/{id}/file'), ('post', '/employments/{employment_id}/insurance-coverages'), ('post', '/projects/{id}/tasks'), ('post', '/complaint-channels'), ('patch', '/support-access'), ('post', '/courses/{id}/assign'), ('post', '/vacation-requests/simulate'), ('post', '/me/enrollments/{id}/attempts'), ('post', '/privacy/incidents/{id}/receipt'), ('post', '/public/demo-bookings/{token}/cancel'), ('patch', '/privacy/data-banks/{id}'), ('patch', '/platform/notices/{id}'), ('post', '/overtime-records/approve'), ('post', '/surveys/{id}/responses'), ('post', '/employments/{employment_id}/bank-accounts'), ('post', '/time-punches/batch'), ('post', '/courses/{id}/lessons'), ('post', '/onboarding-templates/{id}/new-version'), ('patch', '/platform/web-testimonials/{id}'), ('patch', '/projects/{id}/members/{member_id}'), ('post', '/ppe-items'), ('post', '/training-plans/{id}/items'), ('post', '/public/careers/jobs/{slug}/applications'), ('patch', '/ppe-items/{id}'), ('post', '/overtime-records/reject'), ('get', '/surveys/{id}/enps'), ('post', '/me/internal-jobs/{requisition_id}/apply'), ('post', '/headcount-scenarios/{id}/lines'), ('post', '/employments/{employment_id}/pension-affiliations'), ('post', '/payroll-concepts/{id}/validate'), ('post', '/absences/{id}/register'), ('post', '/platform/subscriptions/{id}/invoices'), ('post', '/recognitions/{id}/comments'), ('post', '/contractors/{id}/withholding-suspensions'), ('get', '/surveys/{id}/heatmap'), ('patch', '/review-templates/{id}'), ('patch', '/privacy/processors/{id}'), ('post', '/agrarian-benefit-options'), ('put', '/offboarding-processes/{id}/exit-interview'), ('post', '/payroll-periods/{id}/incidents/bulk'), ('post', '/public/offer-responses/{token}/accept'), ('post', '/provision-runs'), ('post', '/profit-sharing-distributions'), ('post', '/sst/incidents/{id}/authority-notification'), ('get', '/review-cycle-participants/{id}/results'), ('post', '/platform/statutory-file-layouts'), ('patch', '/expense-categories/{id}'), ('post', '/me/benefit-enrollments'), ('post', '/scorecard-templates/{id}/new-version'), ('post', '/attendance-crews/{id}/punches'), ('post', '/payroll-periods/{id}/payslips'), ('get', '/compliance/inspection-files/{id}/download-link'), ('get', '/me/surveys/{id}'), ('post', '/me/referrals'), ('post', '/vacation-schedules/{id}/lines'), ('post', '/action-plans/{id}/items'), ('patch', '/privacy/impact-assessments/{id}'), ('patch', '/construction-works/{id}'), ('post', '/me/courses/{course_id}/enroll'), ('post', '/grievances/{id}/involved-people'), ('patch', '/platform/web-popups/{id}'), ('post', '/payroll-runs'), ('post', '/partner/clients'), ('post', '/kiosk/{device_id}/punches'), ('post', '/platform/statutory-file-layouts/{id}/verify'), ('patch', '/kb-categories/{id}'), ('post', '/one-on-ones/{id}/items'), ('post', '/shift-swap-requests'), ('post', '/withholding-certificates'), ('post', '/declaration-files'), ('post', '/payroll-concepts/{id}/duplicate'), ('post', '/construction-assignments'), ('post', '/payroll-periods/{id}/complementary'), ('post', '/employments/{employment_id}/personnel-actions'), ('post', '/attendance-crews/{id}/members'), ('post', '/sst/corrective-actions/{id}/evidence'), ('post', '/partner-access'), ('patch', '/complaint-channels/{id}'), ('delete', '/sst/incidents/{id}'), ('post', '/ticket-queues'), ('post', '/payroll-periods/{id}/consume-time'), ('post', '/document-categories'), ('post', '/platform/web-testimonials/{id}/confirm-permission'), ('patch', '/document-categories/{id}'), ('get', '/expense-payment-batches/{id}/file'), ('patch', '/goal-cycles/{id}'), ('post', '/sst/programs'), ('post', '/payroll-groups/{id}/members'), ('post', '/public/demo-bookings'), ('patch', '/recruitment-pipelines/{id}'), ('post', '/kb-categories'), ('post', '/vacation-schedules'), ('post', '/me/enrollments/{id}/attempts/{attempt_id}/submit'), ('patch', '/potential-questionnaires/{id}'), ('patch', '/bank-file-templates/{id}'), ('post', '/surveys/{id}/new-version'), ('patch', '/action-plans/{id}/items/{item_id}'), ('post', '/objectives/{id}/key-results'), ('put', '/courses/{id}/assessment'), ('post', '/sst/committees/{id}/members'), ('patch', '/me/skills/{id}'), ('patch', '/ticket-queues/{id}'), ('post', '/surveys/{id}/remind'), ('post', '/expense-accounting-entries'), ('post', '/compliance/evaluations'), ('post', '/talent-reviews/{id}/placements'), ('post', '/me/development-plan-actions/{id}/progress'), ('post', '/announcements/{id}/acknowledgements'), ('post', '/offers/{id}/hire'), ('post', '/talent-reviews/{id}/agreements'), ('post', '/me/privacy/consents'), ('post', '/employments/{employment_id}/payroll-regime'), ('get', '/surveys/{id}/comments'), ('put', '/preboarding/{token}/form'), ('patch', '/expense-reports/{id}/items/{item_id}'), ('post', '/contractor-payment-batches'), ('post', '/employments/{employment_id}/work-schedules'), ('patch', '/headcount-budgets/{id}'), ('post', '/platform/backups'), ('post', '/payroll-periods/{id}/parallel-comparisons'), ('post', '/expense-reports/{id}/items/{item_id}/receipt'), ('patch', '/development-plans/{id}/actions/{action_id}'), ('post', '/company-events/{id}/attendance'), ('post', '/headcount-budgets'), ('post', '/documents/{id}/versions'), ('post', '/expense-payment-batches'), ('get', '/surveys/{id}/results'), ('patch', '/public/signups/{token}'), ('put', '/job-profiles/{id}/competency-profile'), ('post', '/public/signups'), ('post', '/payroll-periods/{id}/payslips/publish'), ('post', '/attendance-corrections'), ('post', '/employments/{employment_id}/health-regimes'), ('post', '/me/attendance/app-punches'), ('patch', '/payroll-groups/{id}'), ('patch', '/projects/{id}/tasks/{task_id}'), ('post', '/privacy/subject-requests/{id}/export'), ('post', '/expense-categories')}
# API-5 · Autorizar un asistente crea su token (201); revocarlo es una transición (409 si ya estaba revocado).
STATE_ACTIONS |= {('post', '/mcp/authorizations/{id}/revoke'), ('post', '/channels/whatsapp/connect')}
CREATED = {('post', '/me/calendar-links'), ('post', '/candidates/{id}/external-assessments'), ('post', '/projects/{id}/members'), ('post', '/pay-equity-reports'), ('post', '/ticket-categories'), ('post', '/catalogs/{code}/items'), ('post', '/public/articles/{slug}/comments'), ('post', '/platform/web-popups'), ('post', '/sst/programs/{id}/activities'), ('post', '/disciplinary-reports'), ('post', '/expense-reports/{id}/items'), ('post', '/development-plans/{id}/actions'), ('post', '/me/skills'), ('post', '/payroll-groups'), ('post', '/review-cycle-participants/{id}/reviewers'), ('post', '/health-providers'), ('post', '/legal-parameters/{id}/add-value'), ('post', '/public/complaints'), ('post', '/contract-renewal-batches'), ('post', '/announcements/{id}/revise'), ('post', '/agrarian-season-calls'), ('post', '/review-templates/{id}/new-version'), ('post', '/privacy/retention-policies/{id}/simulate'), ('post', '/org-unit-types'), ('post', '/legal-entities/{id}/labor-regime-change'), ('post', '/platform/backups/{id}/restores'), ('post', '/me/salary-advances'), ('post', '/partner/batch-runs'), ('post', '/employments/{employment_id}/personnel-actions/propose'), ('post', '/sst/elections/{id}/candidates'), ('post', '/branding/domains'), ('post', '/sst/risk-matrices/{id}/new-version'), ('post', '/document-requests'), ('post', '/review-cycles/{id}/participants'), ('post', '/sst/inspection-findings/{id}/corrective-action'), ('post', '/sst/agent-monitorings'), ('post', '/payroll-periods/{id}/payment-batches'), ('post', '/accounting-accounts'), ('post', '/privacy/officers'), ('post', '/public/surveys/{code}/responses'), ('post', '/disciplinary-fault-types'), ('post', '/tickets/{id}/articles'), ('post', '/succession-plans/{id}/candidates'), ('post', '/employments/{employment_id}/insurance-coverages'), ('post', '/projects/{id}/tasks'), ('post', '/grievances/{id}/proceedings'), ('post', '/complaint-channels'), ('post', '/me/enrollments/{id}/attempts'), ('post', '/recognition-badges'), ('post', '/certificates'), ('post', '/privacy/impact-assessments'), ('post', '/employments/{employment_id}/life-insurance-declarations'), ('post', '/sla-policies'), ('post', '/team-announcements'), ('post', '/contractors/{id}/engagements'), ('post', '/public/privacy-requests'), ('post', '/overtime-records/approve'), ('post', '/surveys/{id}/responses'), ('post', '/employments/{employment_id}/bank-accounts'), ('post', '/bank-file-templates'), ('post', '/onboarding-templates/{id}/new-version'), ('post', '/courses/{id}/lessons'), ('post', '/ppe-items'), ('post', '/training-plans/{id}/items'), ('post', '/compensation-proposals/{id}/comments'), ('post', '/public/careers/jobs/{slug}/applications'), ('post', '/overtime-records/reject'), ('post', '/catalogs'), ('post', '/reports/{id}/schedules'), ('post', '/complaint-channels/{id}/complaints'), ('post', '/me/internal-jobs/{requisition_id}/apply'), ('post', '/documents'), ('post', '/headcount-scenarios/{id}/lines'), ('post', '/employments/{employment_id}/pension-affiliations'), ('post', '/platform/subscriptions/{id}/invoices'), ('post', '/me/sst-incidents'), ('post', '/recognitions/{id}/comments'), ('post', '/contractors/{id}/withholding-suspensions'), ('post', '/time-punches/{id}/correct'), ('post', '/position-requests'), ('post', '/agrarian-benefit-options'), ('post', '/payroll-periods/{id}/incidents/bulk'), ('post', '/public/newsletter-subscriptions'), ('post', '/privacy/retention-runs/{id}/approve'), ('post', '/privacy/purposes'), ('post', '/provision-runs'), ('post', '/review-cycles/{id}/calibration-sessions'), ('post', '/people/{id}/emergency-contacts'), ('post', '/ai/drafts'), ('post', '/profit-sharing-distributions'), ('post', '/platform/statutory-file-layouts'), ('post', '/me/benefit-enrollments'), ('post', '/scorecard-templates/{id}/new-version'), ('post', '/me/privacy/requests'), ('post', '/insurance-policies'), ('post', '/people/{id}/addresses'), ('post', '/sst/safety-equipment'), ('post', '/review-templates'), ('post', '/me/referrals'), ('post', '/vacation-schedules/{id}/lines'), ('post', '/document-templates/{id}/generate'), ('post', '/accounting-export-templates'), ('post', '/platform/legal-parameter-publications'), ('post', '/action-plans/{id}/items'), ('post', '/payroll-periods/{id}/client-approval'), ('post', '/rating-scales'), ('post', '/public/grievance-channels/{slug}/complaints'), ('post', '/me/courses/{course_id}/enroll'), ('post', '/grievances/{id}/involved-people'), ('post', '/vacation-policies'), ('post', '/sst/inspections/{id}/findings'), ('post', '/payroll-runs'), ('post', '/partner/clients'), ('post', '/kiosk/{device_id}/punches'), ('post', '/report-catalog/export'), ('post', '/review-cycles/{id}/clone'), ('post', '/one-on-ones/{id}/items'), ('post', '/shift-swap-requests'), ('post', '/construction-works'), ('post', '/withholding-certificates'), ('post', '/payroll-concepts/{id}/duplicate'), ('post', '/push-devices'), ('post', '/construction-assignments'), ('post', '/payroll-periods/{id}/complementary'), ('post', '/employments/{employment_id}/personnel-actions'), ('post', '/attendance-crews/{id}/members'), ('post', '/privacy/consents'), ('post', '/partner-access'), ('post', '/ticket-queues'), ('post', '/support-access/grants'), ('post', '/document-categories'), ('post', '/payroll-variance-thresholds'), ('post', '/privacy/processors'), ('post', '/sst/drills'), ('post', '/help/escalations'), ('post', '/ticket-response-templates'), ('post', '/ai/drafts/{id}/regenerate'), ('post', '/sst/programs'), ('post', '/payroll-groups/{id}/members'), ('post', '/public/demo-bookings'), ('post', '/contractor-engagements/{id}/renew'), ('post', '/sst/incidents/{id}/files'), ('post', '/kb-categories'), ('post', '/vacation-schedules'), ('post', '/company-values'), ('post', '/offers/{id}/revise'), ('post', '/grievances/{id}/messages'), ('post', '/platform/notices'), ('post', '/goal-cycles'), ('post', '/surveys/{id}/new-version'), ('post', '/ppe-requirements'), ('post', '/objectives/{id}/key-results'), ('post', '/salary-policies'), ('post', '/employments/{employment_id}/cost-distributions'), ('post', '/public/grievance-channels/{slug}/messages'), ('post', '/loans/{id}/refinance'), ('post', '/privacy/impact-assessments/{id}/new-version'), ('post', '/certificate-requests'), ('post', '/expense-accounting-entries'), ('post', '/accounting-entries/{id}/reverse'), ('post', '/sst/elections/{id}/votes'), ('post', '/tickets/{id}/messages'), ('post', '/import-profiles'), ('post', '/talent-reviews/{id}/placements'), ('post', '/survey-templates'), ('post', '/platform/pension-fund-rates'), ('post', '/contracts/{id}/renew'), ('post', '/announcements/{id}/acknowledgements'), ('post', '/calibration-sessions/{id}/adjustments'), ('post', '/potential-questionnaires'), ('post', '/talent-reviews/{id}/agreements'), ('post', '/me/privacy/consents'), ('post', '/employments/{employment_id}/payroll-regime'), ('post', '/me/quick-unlock'), ('post', '/platform/pension-fund-rates/import'), ('post', '/contractor-payment-batches'), ('post', '/me/external-income-declarations'), ('post', '/privacy/consent-texts'), ('post', '/sst/audits'), ('post', '/employments/{employment_id}/work-schedules'), ('post', '/vacation-agreements'), ('post', '/public/leads'), ('post', '/privacy/legal-holds'), ('post', '/platform/backups'), ('post', '/payroll-periods/{id}/parallel-comparisons'), ('post', '/absences/{id}/attachments'), ('post', '/employments/{employment_id}/competency-levels'), ('post', '/headcount-budgets'), ('post', '/job-requisitions/{id}/costs'), ('post', '/platform/web-testimonials'), ('post', '/documents/{id}/versions'), ('post', '/expense-payment-batches'), ('post', '/privacy/data-banks'), ('post', '/candidates/{id}/notes'), ('post', '/reports/{id}/export'), ('post', '/public/signups'), ('post', '/attendance-corrections'), ('post', '/employments/{employment_id}/health-regimes'), ('post', '/platform/invoices/{id}/payments'), ('post', '/me/attendance/app-punches'), ('post', '/analytics/views'), ('post', '/privacy/subject-requests/{id}/export'), ('post', '/expense-categories'), ('post', '/objectives/{id}/check-ins')}
CREATED |= {('post', '/mcp/authorizations')}

# Parámetros de consulta declarados de algunas operaciones de EXTRA (además responden 400 invalid_filter).
_q = lambda name, desc, required=False, fmt=None: {"name": name, "in": "query", "required": required, "description": desc,
                                                   "schema": {"type": "string", **({"format": fmt} if fmt else {})}}
QUERY = {
    ("get", "/partner/obligations"): [_q("tenant_id", "Solo los vencimientos de esta organización cliente (uuid)")],
    ("get", "/reports/group-consolidation"): [_q("currency", "Moneda de reporte ISO 4217 (por defecto, la de la organización)"), _q("as_of", "Fecha del tipo de cambio (AAAA-MM-DD; por defecto, hoy)", fmt="date")],
    ("get", "/analytics/executive"): [_q("from", "Primer mes (AAAA-MM)"), _q("to", "Último mes (AAAA-MM)"), _q("legal_entity_id", "Empresa"), _q("site_id", "Sede"), _q("org_unit_id", "Unidad (incluye sus descendientes)"), _q("job_profile_id", "Puesto"), _q("manager_employment_id", "Jefe (incluye subordinados indirectos)")],
    ("get", "/analytics/default-dashboard"): [_q("from", "Primer mes (AAAA-MM)"), _q("to", "Último mes (AAAA-MM)"), _q("legal_entity_id", "Empresa"), _q("site_id", "Sede"), _q("org_unit_id", "Unidad (incluye sus descendientes)"), _q("job_profile_id", "Puesto"), _q("manager_employment_id", "Jefe (incluye subordinados indirectos)")],
    ("get", "/dashboards/{id}/render"): [_q("from", "Primer mes (AAAA-MM)"), _q("to", "Último mes (AAAA-MM)"), _q("legal_entity_id", "Empresa"), _q("site_id", "Sede"), _q("org_unit_id", "Unidad (incluye sus descendientes)"), _q("job_profile_id", "Puesto"), _q("manager_employment_id", "Jefe (incluye subordinados indirectos)")],
    ("get", "/report-catalog"): [_q("q", "Buscar por nombre o descripción"), _q("category", "Categoría (people, compensation, time, talent, recruiting)")],
    ("get", "/ai/drafts"): [_q("filter[status]", "proposed, accepted, edited o rejected")],
    ("get", "/analytics/turnover-risk"): [_q("filter[org_unit_id]", "Unidad (uuid)"), _q("filter[employment_id]", "Relación laboral (uuid)"), _q("filter[risk_level]", "low, medium o high")],
    ("get", "/sst/records/download"): [_q("code", "Registro (accidents, occupational_diseases, dangerous_incidents, medical_exams, monitorings, inspections, statistics, safety_equipment, trainings_drills, audits)", True), _q("from", "Desde (AAAA-MM-DD)", True, "date"), _q("to", "Hasta (AAAA-MM-DD)", True, "date"), _q("legal_entity_id", "Empresa"), _q("format", "full o simplified (MYPE)")],
    ("get", "/sst/dashboard"): [_q("legal_entity_id", "Empresa"), _q("site_id", "Sede"), _q("from", "Desde (AAAA-MM-DD)", fmt="date"), _q("to", "Hasta (AAAA-MM-DD)", fmt="date")],
    ("get", "/sst/committee-requirement"): [_q("legal_entity_id", "Empresa", True), _q("as_of", "Fecha de referencia (AAAA-MM-DD)", fmt="date")],
    ("get", "/sst/training-record"): [_q("year", "Año"), _q("filter[employment_id]", "Relación laboral"), _q("filter[legal_entity_id]", "Empresa")],
    ("get", "/sst/medical-fitness/expiring"): [_q("days", "Días de aviso (por defecto, el parámetro sst.aviso_examen_dias)"), _q("filter[site_id]", "Sede")],
    ("get", "/unions/{id}/leave-balances"): [_q("year", "Año (AAAA); por defecto el actual")],
    ("get", "/unions/{id}/dues-report"): [_q("period", "Periodo AAAA-MM", True)],
    ("get", "/compliance/indicators"): [_q("legal_entity_id", "Empresa")],
    ("get", "/compliance/mailbox-checks"): [_q("legal_entity_id", "Empresa")],
    ("get", "/helpdesk/knowledge"): [_q("q", "Texto a buscar"), _q("category_id", "Categoría (uuid)"), _q("for_ticket_id", "Solicitud cuyo solicitante define la audiencia (uuid)")],
    ("get", "/helpdesk/suggestions"): [_q("subject", "Asunto que escribe el solicitante", True)],
    ("get", "/helpdesk/report"): [_q("from", "Desde (AAAA-MM-DD, fecha de creación)", fmt="date"), _q("to", "Hasta (AAAA-MM-DD)", fmt="date"), _q("queue_id", "Cola (uuid)"), _q("category_id", "Tipo de solicitud (uuid)")],
    ("get", "/celebrations"): [_q("from", "Desde (fecha)"), _q("to", "Hasta (fecha; máximo 62 días)")],
    ("get", "/surveys/{id}/results"): [_q("legal_entity_id", "Empresa"), _q("site_id", "Sede"), _q("org_unit_id", "Unidad (con sus subunidades)")],
    ("get", "/surveys/{id}/heatmap"): [_q("legal_entity_id", "Empresa"), _q("site_id", "Sede")],
    ("get", "/surveys/{id}/enps"): [_q("by", "Segmento para desglosar: org_unit, site, legal_entity o tenure_band")],
    ("get", "/surveys/{id}/preview"): [_q("language", "Idioma de la vista previa (es, en o pt)")],
    ("get", "/enps-trend"): [_q("kind", "Tipo de encuesta (por defecto, todas las que tienen pregunta de eNPS)")],
    ("get", "/employments/{employment_id}/career-gaps"): [_q("target_job_profile_id", "Puesto destino (uuid)", True)],
    ("get", "/succession-matrix"): [_q("org_unit_id", "Unidad (uuid; incluye sus subunidades)")],
    ("get", "/talent-reviews/{id}/nine-box"): [_q("org_unit_id", "Unidad para el análisis (uuid; incluye sus subunidades)")],
    ("get", "/contractor-reports/fourth-category"): [_q("legal_entity_id", "Empresa (uuid)", True), _q("period", "Mes AAAA-MM (fecha de pago de los recibos)", True)],
    ("get", "/contractor-labor-indicators"): [_q("legal_entity_id", "Empresa (uuid)"), _q("as_of", "Fecha (AAAA-MM-DD); por defecto hoy")],
    ("get", "/shift-planner"): [_q("from", "Desde (AAAA-MM-DD)", True), _q("to", "Hasta (AAAA-MM-DD; máximo 93 días)", True), _q("filter[org_unit_id]", "Unidad (incluye sus unidades hijas)"), _q("filter[site_id]", "Sede"), _q("filter[employment_id]", "Relación laboral")],
    ("get", "/employments/{employment_id}/expected-days"): [_q("from", "Desde (AAAA-MM-DD)", True), _q("to", "Hasta (AAAA-MM-DD; máximo 93 días)", True)],
    ("get", "/employments/{employment_id}/time-policy"): [_q("date", "Fecha (AAAA-MM-DD); por defecto hoy")],
    ("get", "/work-schedule-legal-limits"): [_q("as_of", "Fecha (AAAA-MM-DD); por defecto hoy"), _q("labor_regime_code", "Régimen laboral")],
    ("get", "/me/schedule"): [_q("from", "Desde (AAAA-MM-DD); por defecto el lunes de esta semana"), _q("to", "Hasta (AAAA-MM-DD; máximo 93 días)")],
    ("get", "/me/schedule/swap-candidates"): [_q("shift_assignment_id", "Mi turno publicado (uuid)", True)],
    ("get", "/attendance-unmatched-punches"): [_q("filter[status]", "pending (por defecto), resolved o discarded"), _q("filter[device_id]", "Dispositivo (uuid)")],
    ("get", "/labor-cost"): [_q("legal_entity_id", "Empresa (uuid)", True), _q("period", "Mes AAAA-MM", True)],
    ("get", "/accounting-entries/{id}/drilldown"): [_q("account_code", "Cuenta contable"), _q("cost_center_id", "Centro de costo (uuid)")],
    ("get", "/payslips"): [_q("filter[payroll_period_id]", "Periodo de planilla"), _q("filter[employment_id]", "Relación laboral"), _q("filter[status]", "Estado: generated, published, viewed, acknowledged, voided"), _q("filter[legal_entity_id]", "Empresa"), _q("filter[pending_acknowledgement]", "Solo las que esperan acuse (1)")],
    ("get", "/me/payslips"): [_q("employment_id", "Relación propia; por defecto todas"), _q("include_voided", "Incluir anuladas (1)")],
    ("get", "/public/careers"): [_q("q", "Texto a buscar en el título, la descripción o los requisitos"), _q("modality", "onsite, remote o hybrid"), _q("site_id", "Sede")],
    ("get", "/me/salary-advances/available"): [_q("employment_id", "Relación propia; por defecto la activa más reciente"), _q("period_code", "Periodo AAAA-MM; por defecto el mes actual")],
    ("get", "/profit-sharing-distributions"): [_q("filter[legal_entity_id]", "Empresa (uuid)"), _q("filter[fiscal_year]", "Ejercicio (AAAA)", False, "integer")],
    ("get", "/statutory-mapping-check"): [_q("payroll_period_id", "Periodo de planilla (uuid)", True)],
    ("get", "/registry-events"): [_q("legal_entity_id", "Empresa (uuid)"), _q("status", "pending, overdue, included, submitted o confirmed")],
    ("get", "/registry-reconciliation"): [_q("legal_entity_id", "Empresa (uuid)", True)],
    ("get", "/withholding-certificates"): [_q("filter[employment_id]", "Relación laboral"), _q("filter[fiscal_year]", "Ejercicio (AAAA)", False, "integer")],
    ("get", "/payroll-periods/{id}/variance"): [_q("run_id", "Corrida a comparar (uuid); por defecto la vigente del periodo")],
    ("get", "/payroll-periods/{id}/anomalies"): [_q("run_id", "Corrida (uuid); por defecto la vigente del periodo")],
    ("get", "/payroll-variance-thresholds"): [_q("filter[legal_entity_id]", "Empresa (uuid): los umbrales comunes y los de esa empresa")],
    ("get", "/employments/{employment_id}/fifth-category-summary"): [
        _q("fiscal_year", "Ejercicio (AAAA)", True, "integer"),
    ],
    ("get", "/payroll-parallel-comparisons/{id}"): [_q("filter[explained]", "Solo explicadas (1) o sin explicar (0)")],
    ("get", "/payroll-obligations"): [_q("legal_entity_id", "Empresa (uuid)", True), _q("as_of", "Fecha de evaluación (AAAA-MM-DD); por defecto hoy", False, "date")],
    ("get", "/payroll-opening-balances"): [
        _q("filter[employment_id]", "Relación laboral"), _q("filter[fiscal_year]", "Ejercicio (AAAA)", False, "integer"),
        _q("filter[kind]", "Tipo: fifth_income, fifth_withheld, pension_contribution, health_contribution, gratification_base, cts_base, cts_deposit"),
        _q("filter[import_job_id]", "Importación que lo trajo"),
    ],
    ("get", "/payroll-affectation-matrix"): [_q("as_of", "Fecha de vigencia (AAAA-MM-DD); por defecto hoy", False, "date")],
    ("get", "/payroll-accounting-check"): [_q("legal_entity_id", "Empresa (uuid)", True), _q("as_of", "Fecha (AAAA-MM-DD); por defecto hoy", False, "date")],
    ("get", "/accounting-accounts"): [_q("legal_entity_id", "Empresa (uuid): las cuentas comunes y las de esa empresa")],
    ("get", "/legal-parameters"): [_q("as_of", "Fecha de vigencia (AAAA-MM-DD); por defecto hoy", False, "date"), _q("filter[code]", "Código del parámetro"), _q("filter[regime]", "Régimen laboral (incluye los generales del país)"), _q("filter[pending]", "Solo los «por validar» (1)"), _q("q", "Buscar por código o nombre")],
    ("get", "/interviewers"): [_q("q", "Buscar por nombre (máx. 100 caracteres)")],
    ("get", "/pension-fund-rates"): [_q("as_of", "Fecha de vigencia (AAAA-MM-DD); por defecto hoy", False, "date")],
    ("get", "/fifth-category-scale"): [_q("as_of", "Fecha de vigencia (AAAA-MM-DD); por defecto hoy", False, "date")],
    ("get", "/payroll-regimes/{id}/parameters"): [_q("as_of", "Fecha de vigencia (AAAA-MM-DD); por defecto hoy", False, "date"), _q("legal_entity_id", "Empresa (para sus valores propios)")],
    ("get", "/wage-tables"): [_q("as_of", "Fecha de vigencia (AAAA-MM-DD); por defecto hoy", False, "date")],
    ("get", "/wage-tables/{id}"): [_q("as_of", "Fecha de vigencia (AAAA-MM-DD); por defecto hoy", False, "date")],
    ("get", "/legal-updates"): [_q("filter[legal_entity_id]", "Empresa (sus regímenes)"), _q("filter[regime]", "Régimen laboral"), _q("from", "Publicadas desde (AAAA-MM-DD)", False, "date"), _q("to", "Publicadas hasta (AAAA-MM-DD)", False, "date")],
    ("get", "/platform/legal-parameter-publications"): [_q("status", "draft, in_review, published o rejected")],
    ("get", "/platform/pension-fund-rates"): [_q("as_of", "Fecha de vigencia (AAAA-MM-DD); por defecto hoy", False, "date"), _q("country", "País (ISO 3166-1 alfa-2)")],
    ("get", "/employments/{employment_id}/payroll-regime"): [_q("as_of", "Fecha (AAAA-MM-DD); por defecto hoy", False, "date")],
    ("get", "/legal-entities/{id}/agrarian-preferential-workers"): [_q("season_starts_on", "Inicio de la temporada (AAAA-MM-DD)", True, "date")],
    ("get", "/legal-entities/{id}/small-business-status"): [_q("as_of", "Fecha (AAAA-MM-DD); por defecto hoy", False, "date")],
    ("get", "/payroll-runs"): [_q("filter[period_id]", "Periodo de planilla (uuid)"), _q("filter[status]", "queued, running, completed, failed, discarded, approved o closed"), _q("page", "Página"), _q("per_page", "Tamaño de página (máx. 100)")],
    ("get", "/payroll-calculation-order"): [
        _q("as_of", "Fecha de vigencia de los conceptos (AAAA-MM-DD); por defecto hoy", False, "date"),
        _q("regime", "Solo los conceptos que aplican a ese régimen laboral"),
        _q("period_kind", "Solo los conceptos de ese tipo de proceso (regular, gratification, cts, profit_sharing, settlement, special)"),
    ],
    ("get", "/import-profiles"): [_q("filter[entity]", "Tipo de datos (employees, org_structure, salaries…)"), _q("filter[code]", "Código del perfil")],
    ("get", "/platform/health"): [_q("tenant_id", "Organización (uuid): uso de API, errores y almacenamiento solo de ella")],
    ("get", "/platform/health/failed-jobs"): [_q("tenant_id", "Organización (uuid)"), _q("page", "Página"), _q("per_page", "Tamaño de página (máx. 100)")],
    ("get", "/platform/health/outbox-events"): [_q("tenant_id", "Organización (uuid)"), _q("status", "failed o dead")],
    ("get", "/platform/invoices"): [_q("tenant_id", "Organización (uuid)"), _q("status", "draft, observed, issued, paid, overdue o void"), _q("einvoice_status", "not_sent, pending, accepted o rejected"), _q("page", "Página"), _q("per_page", "Tamaño de página (máx. 100)")],
    ("get", "/platform/backups"): [_q("tenant_id", "Organización (uuid)"), _q("kind", "automatic o manual"), _q("status", "running, completed, failed o expired"), _q("page", "Página"), _q("per_page", "Tamaño de página (máx. 100)")],
    ("get", "/platform/backup-restores"): [_q("status", "requested, approved, running, completed, failed o cancelled"), _q("page", "Página"), _q("per_page", "Tamaño de página (máx. 100)")],
    ("get", "/platform/audit-events"): [_q("action", "Código de la acción"), _q("tenant_id", "Organización (uuid)"), _q("platform_user_id", "Usuario de la consola (uuid)"), _q("from", "Desde (fecha)", fmt="date"), _q("to", "Hasta (fecha)", fmt="date"), _q("page", "Página"), _q("per_page", "Tamaño de página (máx. 100)")],
    ("get", "/platform/activity-events"): [_q("tenant_id", "Organización (uuid, obligatoria)", True), _q("user_id", "Usuario de la organización (uuid)"), _q("from", "Desde (fecha)", fmt="date"), _q("to", "Hasta (fecha)", fmt="date"), _q("page", "Página"), _q("per_page", "Tamaño de página (máx. 100)")],
    ("get", "/platform/technical-logs"): [_q("tenant_id", "Organización (uuid)"), _q("user_id", "Usuario (uuid)"), _q("level", "debug, info, notice, warning, error, critical, alert o emergency"), _q("from", "Desde (fecha)", fmt="date"), _q("to", "Hasta (fecha)", fmt="date"), _q("limit", "Máximo de líneas (máx. 500)")],
    ("get", "/me/home"): [
        _q("employment_id", "Relación laboral propia con la que opera (RN-ESS-04); una ajena responde 404. Por defecto la activa más reciente"),
    ],
    ("get", "/me/employment"): [
        _q("employment_id", "Relación laboral propia que se muestra (RN-ESS-04); una ajena responde 404. Por defecto la activa más reciente"),
    ],
    ("get", "/my-team"): [
        _q("filter[level]", "direct: solo reportes directos; indirect: solo indirectos (requiere people.team.view_indirect)"),
        _q("q", "Nombre o código del colaborador"),
    ],
    ("get", "/help/articles"): [
        _q("filter[kind]", "guide, screen, field, tour, release_note, faq o policy (artículos de la organización, AYU-4)"),
        _q("filter[module]", "Código del módulo"),
        _q("screen_key", "Solo los artículos de esa pantalla"),
    ],
    ("get", "/help/search"): [
        _q("q", "Texto a buscar (mínimo 2 caracteres); sin resultados se registra la búsqueda sin datos de la persona (RN-AYU-05)", required=True),
        _q("screen_key", "Pantalla desde la que se busca"),
    ],
    ("get", "/my-team/key-dates"): [
        _q("from", "Desde (AAAA-MM-DD); por defecto hoy", fmt="date"),
        _q("to", "Hasta (AAAA-MM-DD); por defecto 30 días después de from; como máximo 90 días", fmt="date"),
        _q("filter[kind]", "Tipos separados por coma: birthday, anniversary, probation_end, contract_end"),
    ],
    ("get", "/documents/expiring"): [
        _q("within", "Días hacia adelante (1 a 365); por defecto, la anticipación de cada tipo o el parámetro documentos.aviso_vencimiento_dias"),
        _q("include_expired", "true (por defecto) incluye los vencidos"),
        _q("category_id", "Solo los de ese tipo o carpeta"),
        _q("q", "Nombre o código del titular, o título del documento"),
        _q("page", "Página (desde 1)"),
        _q("per_page", "Tamaño de página (hasta 100)"),
    ],
    ("get", "/employments/{employment_id}/documents"): [
        _q("include_archived", "true incluye los archivados"),
        _q("folder", "Código de la carpeta"),
    ],
    ("get", "/documents/{id}/file"): [_q("inline", "true para previsualizar en el navegador (Content-Disposition inline)")],
    ("get", "/documents/{id}/versions/{version}/file"): [_q("inline", "true para previsualizar en el navegador")],
    ("get", "/employments/{employment_id}/linked-documents/{ref}/file"): [_q("inline", "true para previsualizar en el navegador")],
    ("get", "/document-categories"): [_q("include_archived", "true incluye los tipos archivados")],
    ("get", "/absence-subsidies"): [
        _q("filter[status]", "Estados separados por coma (pending_filing, filed, observed, approved, reimbursed, rejected, cancelled)"),
        _q("filter[employment_id]", "Solo los expedientes de esa relación laboral"),
        _q("filter[year]", "Año del descanso (AAAA)"),
        _q("filter[overdue]", "true: solo los por presentar con el plazo vencido"),
        _q("page", "Página (desde 1)"),
        _q("per_page", "Tamaño de página (hasta 100)"),
    ],
    ("get", "/employments/{employment_id}/absence-summary"): [
        _q("from", "Inicio del periodo (AAAA-MM-DD)", True, "date"),
        _q("to", "Fin del periodo (AAAA-MM-DD); hasta 93 días después del inicio", True, "date"),
    ],
    ("get", "/employments/{employment_id}/medical-leave-summary"): [
        _q("year", "Año calendario (AAAA); por defecto el actual"),
    ],
    ("get", "/contracts/expiring"): [
        _q("within", "Días hacia adelante (1 a 365); por defecto, la mayor anticipación de aviso de la empresa de cada contrato"),
        _q("legal_entity_id", "Solo los contratos de esa empresa"),
        _q("include_expired", "true (por defecto) incluye los vencidos sin regularizar"),
        _q("q", "Nombre o código del colaborador, o número del contrato"),
        _q("page", "Página (desde 1)"),
        _q("per_page", "Tamaño de página (hasta 100)"),
    ],
    ("get", "/employments/{id}/timeline"): [
        _q("types", "Tipos separados por coma: hire, movement, compensation, contract, status, termination; vacío = todos los que el usuario puede ver"),
    ],
    ("get", "/employments/{id}/work-data"): [
        _q("as_of", "Fecha (AAAA-MM-DD) de los datos; por defecto hoy (o el ingreso si aún no empezó)", False, "date"),
    ],
    ("get", "/people/{id}/addresses"): [
        _q("history", "true: incluye las direcciones anteriores"),
    ],
    ("get", "/headcount"): [
        _q("as_of", "Fecha (AAAA-MM-DD) de la dotación; por defecto hoy", False, "date"),
        _q("legal_entity_id", "Solo esa empresa"),
        _q("org_unit_id", "Solo esa unidad y sus subunidades"),
        _q("report_currency", "Moneda ISO 4217 del consolidado de costos (CFG-7)"),
    ],
    ("get", "/positions/org-chart"): [
        _q("as_of", "Fecha (AAAA-MM-DD); por defecto hoy", False, "date"),
        _q("legal_entity_id", "Solo esa empresa"),
        _q("org_unit_id", "Solo las posiciones de esa unidad y sus subunidades"),
    ],
    ("get", "/headcount/positions"): [
        _q("org_unit_id", "Unidad cuyas posiciones se explican", True),
        _q("as_of", "Fecha (AAAA-MM-DD); por defecto hoy", False, "date"),
    ],
    ("get", "/personnel-actions"): [
        _q("filter[status]", "Estados separados por coma (draft, pending_approval, approved, scheduled, applied, rejected, cancelled, replaced); por defecto pending_approval, approved y scheduled"),
        _q("filter[kind]", "Tipo de movimiento (promotion, transfer, manager_change, cost_center_change, data_correction)"),
        _q("filter[employment_id]", "Solo los de esa relación laboral"),
        _q("filter[from]", "Desde esa fecha efectiva (AAAA-MM-DD)"),
        _q("filter[to]", "Hasta esa fecha efectiva (AAAA-MM-DD)"),
        _q("page", "Página (desde 1)"),
        _q("per_page", "Tamaño de página (hasta 100)"),
    ],
    ("get", "/position-requests"): [
        _q("status", "draft, submitted, approved, rejected, cancelled o fulfilled (separados por coma)"),
        _q("org_unit_id", "Solo esa unidad"),
        _q("mine", "true: solo las propias"),
    ],
    ("get", "/headcount-scenarios/compare"): [
        _q("ids", "Identificadores de los escenarios separados por coma (de 2 a 4)", True),
    ],
    ("get", "/public/demo-slots"): [_q("from", "Primer día a mostrar (AAAA-MM-DD); por defecto hoy", False, "date")],
    ("get", "/public/quote"): [
        _q("plan", "Código del plan público", True),
        _q("employees", "Cantidad de colaboradores (entero de 1 en adelante)", True),
        _q("cycle", "monthly o annual; por defecto, el ciclo del plan"),
        _q("addons", "Códigos de complementos separados por coma"),
    ],
    ("get", "/platform/metrics"): [
        _q("from", "Inicio del periodo (AAAA-MM-DD); por defecto, hace 30 días", False, "date"),
        _q("to", "Fin del periodo (AAAA-MM-DD); por defecto, hoy", False, "date"),
        _q("plan_id", "Solo las organizaciones suscritas a ese plan"),
    ],
    ("get", "/headcount-budgets"): [
        _q("org_unit_id", "Solo esa unidad"),
        _q("legal_entity_id", "Solo esa empresa"),
        _q("as_of", "Vigentes a esa fecha (AAAA-MM-DD)", False, "date"),
    ],
    ("get", "/people/document-match"): [
        _q("document_type", "Tipo de documento (dni, ce, passport, ptp, cpp, other)", True),
        _q("document_number", "Número del documento", True),
        _q("document_country", "País emisor (ISO 3166-1 alfa-2); por defecto PE"),
    ],
    ("get", "/positions/{id}/occupants"): [
        _q("as_of", "Fecha (AAAA-MM-DD): solo los ocupantes vigentes a ese día", False, "date"),
    ],
    ("get", "/employments/{employment_id}/cost-distributions"): [
        _q("as_of", "Fecha (AAAA-MM-DD): solo la distribución vigente a ese día", False, "date"),
    ],
    ("get", "/org-chart"): [
        _q("as_of", "Fecha (AAAA-MM-DD) de la estructura; por defecto hoy", False, "date"),
        _q("view", "units (por unidades, por defecto) o people (por línea de reporte)"),
    ],
    ("get", "/directory"): [
        _q("q", "Nombre, código de colaborador o puesto"),
        _q("org_unit_id", "Solo la unidad y sus subunidades"),
        _q("site_id", "Solo esa sede"),
        _q("job_profile_id", "Solo ese puesto"),
        _q("page", "Página (desde 1)"),
        _q("per_page", "Tamaño de página (hasta 100)"),
    ],
    ("get", "/platform/tenants/{id}/usage"): [
        _q("from", "Primer día de la historia (AAAA-MM-DD); por defecto, 90 días antes de to", False, "date"),
        _q("to", "Último día de la historia (AAAA-MM-DD); por defecto, hoy", False, "date"),
    ],
    ("get", "/platform/subscriptions/{id}/plan-fit"): [
        _q("plan_id", "Plan contra el que se compara el consumo actual", True),
    ],
    ("get", "/vacation-legal-limits"): [
        _q("labor_regime_code", "Régimen laboral (pe_general, pe_micro, pe_pequena…)", True),
        _q("as_of", "Fecha (AAAA-MM-DD); por defecto hoy", False, "date"),
    ],
    ("get", "/team-calendar"): [
        _q("from", "Primer día (AAAA-MM-DD)", True, "date"),
        _q("to", "Último día, inclusive; hasta 92 días después de from", True, "date"),
        _q("org_unit_id", "Solo las personas de esa unidad"),
    ],
    ("get", "/vacation-balances/{id}/ledger"): [
        _q("period_id", "Solo los movimientos de ese periodo vacacional"),
    ],
    ("get", "/calendar"): [
        _q("from", "Primer día (AAAA-MM-DD)", True, "date"),
        _q("to", "Último día, inclusive; hasta 100 días después de from", True, "date"),
        _q("sources", "Fuentes separadas por coma (holidays, tasks…); vacío = todas las visibles"),
    ],
}

# Campos que se envían al crear pero no vuelven en la respuesta (p. ej. el contenido del archivo).
INPUT_EXTRA = {
    "InspectionFileInput": {"inspection_case_id": {"type": "string", "description": "CUM-6 · Caso de inspección al que pertenece (opcional)"}},
    "SunafilNoticeInput": {"content": {"type": "string", "description": "CUM-7 · Texto de la notificación (solo se guarda su huella SHA-256)"}},
    "UnionMembershipInput": {"effective_on": {"type": "string", "format": "date", "description": "SIN-1 · Fecha desde la que rige el cambio (cierra la fila vigente e inserta otra)"}},
    "UnionInput": {"currency": {"type": "string", "description": "SIN-1 · Moneda de la cuota fija (ISO 4217)"}},
    "CollectiveAgreementInput": {"clauses": {"type": "array", "items": {"type": "object", "additionalProperties": True}, "description": "SIN-4 · Cláusulas nuevas: clause_number, title, description, kind (economic|working_conditions|leave|other), payroll_concept_id y amount {amount, currency} para las económicas, leave_days_per_year para las de licencia, valid_from, valid_to"}},
    "AnnouncementInput": {
        "event": {"type": "object", "description": "CIN-4 · Solo para kind=event (exige engagement.announcements.manage_events): starts_at, ends_at, all_day, location_text, registration_required, capacity, registration_closes_at"},
    },
    "BenefitEnrollmentInput": {
        "dependent_ids": {"type": "array", "items": {"type": "string"}, "description": "BNF-3 · RN-BNF-06 · Derechohabientes registrados en la ficha que se incluyen"},
        "accept_cost": {"type": "boolean", "description": "BNF-3 · Aceptación expresa del descuento cuando el beneficio tiene copago"},
    },
    "RecognitionInput": {
        "recipient_employment_ids": {"type": "array", "items": {"type": "string"}, "description": "REC-2 · Personas reconocidas (relaciones laborales vigentes); nadie se reconoce a sí mismo"},
    },
    "DevelopmentPlanInput": {
        "gap_competency_ids": {"type": "array", "items": {"type": "string"}, "description": "CAR-1 · Competencias con brecha frente al puesto (o al puesto destino) que se cargan como acciones de partida"},
    },
    "TalentReviewInput": {
        "participant_user_ids": {"type": "array", "items": {"type": "string"}, "description": "CAR-7 · Usuarios autorizados a ver la sesión (además de quien la crea)"},
    },
    "FeedbackRequestInput": {"asked_employment_id": {"type": "string", "nullable": True, "description": "FBK-3 · En lugar de asked_user_id: la persona elegida del directorio; su usuario se resuelve en el servidor"}},
    "OneOnOneSeriesInput": {"first_meeting_at": {"type": "string", "format": "date-time", "description": "FBK-1 · Fecha y hora de la primera reunión; las siguientes se programan según la frecuencia"}},
    "CandidateInput": {
        "document_number": {"type": "string", "nullable": True, "description": "ATS-6 · RN-ATS-05 · Documento de identidad: se guarda cifrado con índice ciego para no duplicar la ficha"},
        "cv_text": {"type": "string", "nullable": True, "description": "ATS-7 · Texto del CV para la búsqueda de texto completo en la base de talento"},
    },
    "ReviewInput": {"answers": {"type": "array", "items": {"type": "object"}, "description": "DES-4 · Respuestas: question_id (pregunta del formulario) o section_id + competency_id (competencia del perfil del puesto), rating dentro de la escala y comment"}},
    "ReviewCycleInput": {"level_templates": {"type": "array", "items": {"type": "object"}, "description": "DES-2 · Formulario por nivel de puesto: job_level_id y review_template_id (publicado)"}},
    "OnboardingProcessInput": {
        "person": {"type": "object", "description": "ONB-1 · Datos básicos del futuro colaborador: first_names, paternal_surname, maternal_surname, document_type, document_number, personal_email (recibe el enlace), mobile_phone"},
        "hire": {"type": "object", "description": "ONB-1 · Propuesta de alta: legal_entity_id, hire_date, contract_type_id y opcionalmente job_profile_id, position_id, org_unit_id, site_id, manager_employment_id, work_modality, kind, worker_category, labor_regime_code, probation_ends_on, contract_end_date"},
        "documents": {"type": "array", "items": {"type": "object"}, "description": "ONB-1 · Documentos que se piden (code, title); por defecto el documento de identidad"},
    },
    "OnboardingTemplateInput": {
        "tasks": {"type": "array", "items": {"type": "object"}, "description": "ONB-3 · Tareas: title, description, milestone (pre_start, day_1, week_1, day_30, day_60, day_90), offset_days, assignee_kind (new_hire, manager, hr, it, buddy, role, user), assignee_role_id, assignee_user_id, task_kind, is_required, weight, compliance_code"},
        "compliance_removal_reason": {"type": "string", "description": "RN-ONB-09 · Motivo obligatorio al quitar tareas de cumplimiento del ingreso; queda como constancia"},
    },
    "ContractorInput": {
        "person": {"type": "object", "description": "LOC-1 · Persona nueva del prestador (first_names, paternal_surname, maternal_surname) si no se indica person_id"},
    },
    "ContractorInvoiceInput": {
        "file_base64": {"type": "string", "description": "LOC-2 · Archivo del recibo (PDF, XML o imagen) en base64; con file_name"},
        "file_name": {"type": "string", "description": "LOC-2 · Nombre del archivo del recibo (extensión pdf, xml, png o jpg)"},
    },
    "TenantInput": {
        "admin_name": {"type": "string", "description": "Alta (SAS-2): nombre del primer administrador, que recibe la invitación"},
        "admin_email": {"type": "string", "format": "email", "description": "Alta (SAS-2): correo del primer administrador"},
        "legal_name": {"type": "string", "description": "Alta (SAS-2): razón social de la primera empresa"},
        "tax_id": {"type": "string", "description": "Alta (SAS-2): número fiscal de la primera empresa (RUC en Perú)"},
        "module_codes": {"type": "array", "items": {"type": "string"}, "description": "Alta (SAS-2): módulos que se activan además de los base"},
        "plan_id": {"type": "string", "nullable": True, "description": "Alta (SAS-4): plan de la suscripción; activa sus módulos (en prueba si hay fecha de fin)"},
    },
    "EmploymentInput": {
        "person": {"type": "object", "description": "Ingreso (COL-2) de una persona nueva: nombres, apellidos y documento (document_type, document_number, document_country); si el documento ya existe responde 409 person_exists con la persona"},
        "health_scheme": {"type": "string", "enum": ["essalud", "eps", "sis", "other"], "description": "Régimen de salud inicial (por defecto essalud)"},
        "pay_frequency": {"type": "string", "enum": ["monthly", "biweekly", "weekly", "daily", "hourly"], "description": "Periodicidad del sueldo inicial (exige people.employments.salary.edit junto con base_salary)"},
    },
    "JobProfileInput": {"change_reason": {"type": "string", "description": "Motivo del cambio de la descripción (queda en la nueva versión, ORG-5)"}},
    "SupportSessionInput": {"duration_minutes": {"type": "integer", "description": "Duración de la sesión en minutos (hasta la configuración global support.max_session_minutes)"}},
    "SignatureRequestInput": {"send": {"type": "boolean", "description": "Enviar a firma al crear (requiere documents.signature_requests.send)"}},
    "ImportJobInput": {"content_base64": {"type": "string", "description": "Contenido del archivo CSV o XLSX en base64 (IMP-1)"}},
    "TimesheetInput": {"copy_previous": {"type": "boolean", "description": "TSH-2 · Al crear: copiar las horas de la semana anterior que siguen siendo imputables"}},
    "TimeBankMovementInput": {"minutes": {"type": "integer", "description": "BHO-3 · Minutos del ajuste: positivos suman, negativos restan (distinto de cero)"}},
}
# Esquemas cuya entrada admite solo estos campos (el resto lo calcula el servidor).
INPUT_ONLY = {
    # API-1 · Lo que define quien crea el token; prefijo, dueño, uso y estado los calcula el servidor.
    "ApiTokenInput": {"name", "kind", "scopes", "expires_at", "ip_allowlist", "rate_limit_per_minute"},
    # API-4 · Nombre, dirección y eventos; el secreto lo genera el servidor y el estado va por acciones.
    "WebhookEndpointInput": {"name", "url", "events"},
    # INT-1 · INT-5 · Lo que se configura; estado, salud y ejecuciones los calcula el sistema.
    "IntegrationConnectionInput": {"connector_code", "name", "legal_entity_id", "config", "credentials", "use_fake_adapter"},
    "SsoConnectionInput": {"name", "protocol", "issuer", "metadata_url", "client_id", "client_secret", "certificate", "domains", "enforced", "auto_provision", "default_role_id", "group_role_map"},
    # DEN-7 · El comité: empresa, sede, tipo, miembros y vigencia; los problemas de conformación los calcula el sistema.
    "HarassmentCommitteeInput": {"legal_entity_id", "site_id", "kind", "members", "term_start", "term_end", "status"},
    # DIS-1 · Lo que registra RRHH al abrir el caso; estado, plazos y decisión se mueven por acciones.
    "DisciplinaryCaseInput": {"employment_id", "kind", "fault_type_id", "severity", "internal_rule_reference", "incident_on", "owner_user_id", "facts"},
    # CUM · SIN · Lo que se captura; estados, huellas, plazos calculados y nombres los pone el sistema.
    "ComplianceObligationInput": {"responsible_user_id", "due_on", "next_review_on", "notes"},
    "InspectionFileInput": {"employment_ids", "period_from", "period_to", "title"},
    "SunafilNoticeInput": {"legal_entity_id", "authority", "notice_reference", "notice_kind", "subject", "deposited_at", "response_days", "response_day_kind", "responsible_user_id", "document_id"},
    "EvidenceExportInput": {"subject_type", "subject_id", "purpose"},
    "UnionInput": {"legal_entity_id", "name", "registry_number", "kind", "dues_calculation", "dues_amount", "dues_percentage", "dues_concept_id"},
    "UnionMembershipInput": {"union_id", "employment_id", "is_representative", "representative_role", "dues_authorized", "authorization_document_id", "valid_from", "valid_to", "end_reason"},
    "CollectiveAgreementInput": {"union_id", "title", "signed_on", "valid_from", "valid_to", "coverage", "scope_filters", "document_id", "continuity_decision", "continuity_note"},
    # CIN-1 · Lo que redacta el autor; estado, versión, revisión y publicación los maneja el sistema.
    "AnnouncementInput": {"title", "body", "kind", "requires_read_confirmation", "is_pinned", "allow_comments", "publish_at", "expires_at", "channels", "attachment_file_ids", "cover_file_id", "audience_all", "audience", "event"},
    # ENC-1 · Lo que RRHH define de la encuesta; estado, versión y fechas de cada estado los maneja el sistema.
    "SurveyInput": {"title", "kind", "description", "is_anonymous", "min_responses_per_segment", "survey_template_id", "template_code", "dimensions", "languages", "opens_at", "closes_at", "reminder_every_days", "min_participation_pct", "delivery", "trigger", "trigger_day_offset", "recurrence", "legal_entity_id", "questions", "audiences"},
    # ENC-7 · Lo que se define del plan; avance, estado y puntajes vienen de las acciones y de las mediciones.
    "ActionPlanInput": {"survey_id", "org_unit_id", "title", "description", "dimension", "owner_user_id", "due_on"},
    # BNF · REC · Lo que se envía al crear; estados, nombres derivados y contadores los calcula el sistema.
    "BenefitInput": {"code", "name", "category", "description", "provider_name", "legal_entity_id", "is_legal", "is_remunerative", "cost_employer", "cost_employee", "payroll_concept_id", "employer_payroll_concept_id", "requires_enrollment", "requires_approval", "allows_dependents", "max_dependents", "capacity", "show_value", "usage_instructions", "starts_on", "ends_on", "plans", "rules"},
    "BenefitEnrollmentWindowInput": {"name", "benefit_id", "legal_entity_id", "opens_on", "closes_on"},
    "BenefitEnrollmentInput": {"benefit_id", "employment_id", "benefit_plan_id", "starts_on", "life_event", "exception_reason"},
    "RecognitionInput": {"company_value_id", "recognition_badge_id", "message", "visibility"},
    # LMS-1 · Lo que RRHH define del curso; estado, versión y publicación los maneja el sistema.
    "CourseInput": {"code", "title", "course_category_id", "description", "modality", "duration_minutes", "is_mandatory", "validity_months", "training_provider_id", "passing_score", "certificate_template_id", "compliance_tag", "competency_id", "competency_level"},
    "CourseCategoryInput": {"code", "name", "parent_id"},
    "CourseAssignmentRuleInput": {"course_id", "target_kind", "employment_id", "org_unit_id", "job_profile_id", "site_id", "legal_entity_id", "due_days", "recurrence_months", "is_mandatory"},
    "TrainingPlanInput": {"name", "fiscal_year", "legal_entity_id", "budget_amount", "notes"},
    "TrainingSessionInput": {"course_id", "training_plan_item_id", "title", "starts_at", "ends_at", "site_id", "org_unit_id", "location_text", "meeting_url", "instructor_name", "training_provider_id", "capacity", "cost", "evidence_file_id"},
    # CAR-1 · Lo que se arma del plan; estado, conformidad y avance vienen de las acciones y del servidor.
    "DevelopmentPlanInput": {"employment_id", "title", "origin", "performance_cycle_id", "target_job_profile_id", "starts_on", "due_on", "closing_notes"},
    # CAR-2 · Ruta y sus pasos (steps[{from_job_profile_id, job_profile_id, step_order, typical_months, is_lateral, requirements}]).
    "CareerPathInput": {"name", "description", "job_family_id", "steps"},
    # CAR-4 · Posición crítica y su valoración; los sucesores se manejan con /candidates.
    "SuccessionPlanInput": {"position_id", "criticality", "vacancy_risk", "notes"},
    # CAR-7 · Datos de la sesión y sus participantes autorizados (participant_user_ids).
    "TalentReviewInput": {"name", "org_unit_id", "performance_cycle_id", "potential_questionnaire_id", "scheduled_on", "summary"},
    # FBK-3 · Lo que se elige al dar o pedir feedback; autor, receptor visible y estado vienen del servidor.
    "FeedbackInput": {"about_employment_id", "kind", "content", "visibility", "competency_id", "goal_id", "is_anonymous", "feedback_request_id"},
    "FeedbackRequestInput": {"asked_user_id", "asked_employment_id", "about_employment_id", "question", "due_on", "competency_id", "goal_id"},
    # FBK-1 · Lo que se elige al crear la serie 1:1; el jefe es el vigente del colaborador.
    "OneOnOneSeriesInput": {"report_employment_id", "cadence", "cadence_days"},
    # ATS-6 · Lo que RRHH o el reclutador cargan en la ficha; lo demás lo calcula el sistema.
    "CandidateInput": {"first_name", "last_name", "email", "phone", "location", "source", "source_detail", "summary", "skills", "years_experience", "tags", "talent_pool_opt_in", "salary_expectation", "accommodation_needs", "experiences", "education"},
    "ApplicationInput": {"candidate_id", "requisition_id", "source"},
    "TalentPoolInput": {"name", "description", "candidate_ids"},
    "RecruitmentPipelineInput": {"name", "is_default", "stages"},
    # OKR-1 · OKR-2 · Lo que se edita de un objetivo; estado, avance y aprobación vienen de las acciones y del servidor.
    "ObjectiveInput": {"goal_cycle_id", "level", "owner_employment_id", "org_unit_id", "parent_goal_id", "title", "description", "weight", "visibility", "starts_on", "due_on", "key_results"},
    # CMP-1 · CMP-3 · Catálogos: el estado se cambia con archivar y restaurar.
    "CompetencyInput": {"code", "name", "description", "kind", "family", "scope", "active_from", "active_until", "levels"},
    "SkillInput": {"code", "name", "category", "description", "kind", "max_level", "validity_months"},
    # DES-4 · Guardado parcial de una evaluación: las respuestas y el comentario general (el resto lo pone el servidor).
    "ReviewInput": {"answers", "overall_comment"},
    # OFF-1 · OFF-2 · Lo que RRHH completa del proceso de salida; fechas, motivo y estado vienen del cese y de las acciones.
    "OffboardingProcessInput": {"template_id", "successor_employment_id", "letter_document_id", "charge_letter_document_id", "disciplinary_case_id", "dismissal_justification", "is_rehire_eligible"},
}
# P-25 · Acciones con datos propios: lo que la API valida, para que los formularios usen el tipo generado.
ACTION_BODY = {
    "/attendance-days/{id}/justify": {"type": "object", "required": ["justification"], "properties": {
        "justification": {"type": "string", "minLength": 3, "maxLength": 500}, "kinds": {"type": "array", "items": {"type": "string"}, "description": "Incidencias que cubre; sin este dato, todas las abiertas del día"}}},
    "/approval-requests/{id}/delegate": {"type": "object", "required": ["to_user_id"], "properties": {
        "to_user_id": {"type": "string", "description": "Persona que decidirá en su lugar"}, "comment": {"type": "string", "maxLength": 2000, "nullable": True}}},
    "/applications/{id}/move-stage": {"type": "object", "required": ["stage_id"], "properties": {
        "stage_id": {"type": "string", "description": "Etapa del proceso a la que pasa"}, "comment": {"type": "string"}, "reason": {"type": "string"}}},
}
READONLY = {'scope_breakdown', 'period_feedback', 'probation_review_template_name', 'required_total', 'required_done', 'delayed', 'delay_causes', 'checkpoints', 'goal_cycle_name', 'absence_type_category', 'absence_type_name', 'accepted_at', 'accruing', 'accruing_days', 'accumulated_days', 'accumulation', 'acknowledged_at', 'acknowledgement_comment', 'addenda', 'advance_available', 'affects_attendance', 'allowed_actions', 'applied_fields', 'applied_refs', 'approval', 'approval_request_id', 'approved_at', 'archive_reason', 'archived_at', 'assigned_workers', 'attachments', 'available_days', 'band_position', 'budget_in_uit', 'calendar_days', 'calibrated_rating_label', 'calibrated_score', 'call_deadline', 'cancellation_reason', 'cancelled_at', 'category_name', 'category_pending', 'changed_at', 'cloned_from_cycle_id', 'closed_at', 'compensation_id', 'concept_name', 'construction_work_code', 'construction_work_name', 'contract_type_category', 'contract_type_name', 'cost_center_name', 'counterpart_name', 'counterpart_shift', 'counts', 'created_by_name', 'crosses_midnight', 'current_version', 'cycle_length', 'cycle_name', 'cycle_status', 'days', 'days_to_expiry', 'decided_at', 'decision_reason', 'deregistered_on', 'deregistration_reason', 'document_due_on', 'document_number_masked', 'document_required', 'document_version', 'due_on', 'duplicated_from_plan_id', 'duration_minutes', 'editable', 'effective_reports_to_position_id', 'effective_timezone', 'employee_code', 'employer_paid_days', 'employments', 'entitles_family_allowance', 'evaluation_closed_at', 'exclusion_reason', 'expiring', 'failing', 'failing_since', 'feedback_held_at', 'file_name', 'final_rating_label', 'final_score', 'folder_code', 'folder_id', 'folder_name', 'form', 'full_name', 'has_document', 'has_draft', 'has_logo', 'has_proof', 'heads_units', 'hours', 'in_use', 'invitees', 'is_confidential', 'is_manual', 'is_paid', 'issues', 'job_category_name', 'job_profile_name', 'last_checked_at', 'last_login_at', 'last_seen_at', 'last_used_at', 'launched_at', 'legal', 'legal_entity_name', 'majority_alerted_on', 'managed_by', 'managed_by_flow', 'manager_name', 'medical_attachments', 'members_count', 'mfa_required', 'mime_type', 'mine', 'minutes', 'missing_proof', 'next_run_at', 'nomination_status', 'occupants', 'occupied_seats', 'org_unit_name', 'other_employments', 'overall_score', 'overdue', 'overdue_days', 'overdue_periods', 'overrides', 'owner_name', 'participant_id', 'path', 'payroll_group_name', 'pending_fields', 'pending_validation', 'periods', 'person_name', 'personnel_action_id', 'phone_masked', 'policy', 'position_request_id', 'position_title', 'positions_count', 'previous_salary', 'previous_version_id', 'profiles_count', 'progress', 'published_at', 'rating_scale', 'regime_applied', 'registered_directly', 'registry_status', 'renewed_by_contract_id', 'reopen_reason', 'report_document_id', 'reports_to_title', 'requested_by_name', 'requested_by_user_id', 'requester_name', 'requester_shift', 'required_documents', 'resolved_from', 'responsible_name', 'results_published_at', 'resume_at', 'retro_period_id', 'return_on', 'return_reason', 'review_template_name', 'reviewed_at', 'reviewer_name', 'revision', 'salary_change', 'scope_level', 'segments', 'sent_at', 'shift_code', 'shift_name', 'signature_origin', 'signed_at', 'site_name', 'size_bytes', 'source_id', 'source_type', 'special_regime_applies', 'started_at', 'stats', 'status', 'submitted_at', 'subscribers', 'subsidized_days', 'subsidy_status', 'superseded_by_plan_id', 'termination', 'termination_reason', 'time_consumed_at', 'totals', 'unit', 'valid_to', 'version', 'warnings', 'work_schedule_name', 'workflow_id', 'working_days'}


def parse_fields(spec):
    props, req, sens = {}, [], []
    for tok in spec.split():
        name, typ = tok.split(":", 1)
        optional = name.endswith("?")
        name = name.rstrip("?")
        sensitive = name.endswith("!")
        name = name.rstrip("!")
        if typ == "m":
            sch = {"$ref": "#/components/schemas/Money"}
        elif typ.startswith("e("):
            sch = {"type": "string", "enum": typ[2:-1].split("|")}
        else:
            sch = dict(TYPES[typ])
        if optional and "$ref" not in sch:
            sch["nullable"] = True
        if sensitive:
            sens.append(name)
        props[name] = sch
        if not optional and not sensitive:
            req.append(name)
    return props, req, sens


def op_id(method, path):
    parts = [p for p in re.split(r"[/{}\-_]", path) if p]
    return method + "".join(p[:1].upper() + p[1:] for p in parts)


def path_params(path):
    return [{"name": n, "in": "path", "required": True, "schema": {"type": "string"}}
            for n in re.findall(r"{(\w+)}", path)]


def ref(n):
    return {"$ref": f"#/components/{n}"}


ERRS = {
    "400": ref("responses/BadRequest"), "401": ref("responses/Unauthorized"),
    "403": ref("responses/Forbidden"), "404": ref("responses/NotFound"),
    "409": ref("responses/Conflict"), "422": ref("responses/Unprocessable"),
    "429": ref("responses/TooManyRequests"), "503": ref("responses/UpstreamUnavailable"),
}

# Consultas que pueden responder 422 por una regla de negocio (CFG-7: falta el tipo de cambio).
GET_RULES = {('get', '/interviewers'), ('get', '/recruiting-metrics'), ('get', '/platform/support-sessions'), ('get', '/platform/health/outbox-events'), ('get', '/skill-matrix'), ('get', '/attendance-legal-register'), ('get', '/employments/{employment_id}/absence-summary'), ('get', '/learning-dashboard'), ('get', '/probation-reviews'), ('get', '/surveys/{id}/comments'), ('get', '/contractor-reports/fourth-category'), ('get', '/labor-cost'), ('get', '/dashboards/{id}/render'), ('get', '/me/total-compensation'), ('get', '/band-outliers'), ('get', '/recognition-report'), ('get', '/celebrations'), ('get', '/payroll-accounting-check'), ('get', '/helpdesk/suggestions'), ('get', '/platform/invoices'), ('get', '/fifth-category-scale'), ('get', '/competency-profile-coverage'), ('get', '/payroll-regimes/{id}/parameters'), ('get', '/legal-updates'), ('get', '/public/quote'), ('get', '/employments/{employment_id}/fifth-category-summary'), ('get', '/sst/medical-fitness/expiring'), ('get', '/payroll-calculation-order'), ('get', '/pay-equity/report'), ('get', '/declaration-log'), ('get', '/grievances/{id}/authority-communications/{communication_id}/document'), ('get', '/platform/audit-events'), ('get', '/payroll-obligations'), ('get', '/sst/training-record'), ('get', '/employments/{employment_id}/career-gaps'), ('get', '/platform/pension-fund-rates'), ('get', '/platform/health'), ('get', '/helpdesk/knowledge'), ('get', '/platform/web-metrics'), ('get', '/legal-parameters'), ('get', '/public/demo-slots'), ('get', '/legal-entities/{id}/agrarian-preferential-workers'), ('get', '/enps-trend'), ('get', '/sst/dashboard'), ('get', '/sst/records/download'), ('get', '/surveys/{id}/heatmap'), ('get', '/exchange-rates/convert'), ('get', '/objectives-dashboard'), ('get', '/platform/activity-events'), ('get', '/surveys/{id}/enps'), ('get', '/ppe-expiring'), ('get', '/platform/backup-restores'), ('get', '/employments/{employment_id}/benefit-eligibility'), ('get', '/reports/group-consolidation'), ('get', '/objectives-tree'), ('get', '/me/salary-advances/available'), ('get', '/contractor-labor-indicators'), ('get', '/uniform-orders'), ('get', '/offboarding-turnover-reasons'), ('get', '/competency-gaps'), ('get', '/wage-tables'), ('get', '/conversation-usage'), ('get', '/surveys/{id}/results'), ('get', '/helpdesk/report'), ('get', '/benefit-costs'), ('get', '/wage-tables/{id}'), ('get', '/analytics/default-dashboard'), ('get', '/pension-fund-rates'), ('get', '/sst/committee-requirement'), ('get', '/platform/backups'), ('get', '/platform/health/failed-jobs'), ('get', '/public/careers'), ('get', '/headcount'), ('get', '/employments/{employment_id}/band-position'), ('get', '/analytics/executive'), ('get', '/platform/technical-logs')}
# Operaciones que dependen de un proveedor externo por su puerto (503 upstream_unavailable).
UPSTREAM = {("post", "/exchange-rates/import")}


def errs(*codes):
    return {c: ERRS[c] for c in codes}


def body(schema):
    return {"required": True, "content": {"application/json": {"schema": schema}}}


def ok(schema, desc="Correcto"):
    return {"description": desc, "content": {"application/json": {"schema": schema}}}


def one(name):
    return {"type": "object", "required": ["data"], "properties": {"data": ref(f"schemas/{name}")}}


def many(name):
    return {"type": "object", "required": ["data", "meta"], "properties": {
        "data": {"type": "array", "items": ref(f"schemas/{name}")}, "meta": ref("schemas/PageMeta")}}


# DEN · DIS · Cuerpos multipart (adjuntos limpios de metadatos o cargos de notificación).
_F = {"type": "string", "format": "binary"}
_FS = {"type": "array", "items": _F}
_S = {"type": "string"}
_D = {"type": "string", "format": "date"}
MULTIPART = {
    ("post", "/public/grievance-channels/{slug}/complaints"): (["category", "description"], {"category": _S, "description": _S, "involved_people": _S, "incident_period": _S, "location": _S, "password": {"type": "string", "description": "Clave que elige el denunciante (mínimo 8 caracteres); se guarda solo su huella"}, "anonymous": {"type": "boolean"}, "reporter_name": _S, "reporter_contact": _S, "consent_to_disclose": {"type": "boolean"}, "files[]": _FS}),
    ("post", "/public/grievance-channels/{slug}/messages"): (["code", "password"], {"code": _S, "password": _S, "body": _S, "files[]": _FS}),
    ("post", "/grievances/{id}/proceedings"): (["kind", "detail"], {"kind": {"type": "string", "enum": ["hearing", "evidence", "note"]}, "detail": _S, "occurred_on": _D, "file": _F}),
    ("post", "/grievances/{id}/authority-communications/{communication_id}/register"): (["file", "sent_on"], {"file": _F, "sent_on": _D, "channel": _S, "receipt_reference": _S}),
    ("post", "/disciplinary-cases/{id}/notify"): (["method"], {"method": {"type": "string", "enum": ["e_signature", "physical_receipt"]}, "notified_on": _D, "file": _F}),
    ("post", "/disciplinary-cases/{id}/record-statement"): ([], {"statement": _S, "submitted_on": _D, "file": _F, "none_submitted": {"type": "boolean"}}),
    ("post", "/me/disciplinary-cases/{id}/defense"): (["statement"], {"statement": _S, "file": _F}),
    ("post", "/privacy/incidents/{id}/receipt"): (["file"], {"file": _F}),
    ("post", "/branding/assets"): (["file", "kind"], {"file": _F, "kind": {"type": "string", "enum": ["logo", "logo_dark", "favicon"]}}),
}


def build():
    paths, schemas, rows = {}, {}, []
    used_ids = set()

    def add(path, method, op, epic, phase, perm, public=False):
        op["tags"] = [epic]
        op["x-phase"] = phase
        op["x-permission"] = perm if perm else ("public" if public else "authenticated")
        oid = op_id(method, path)
        assert oid not in used_ids, oid
        used_ids.add(oid)
        op["operationId"] = oid
        if public:
            op["security"] = []
        pp = path_params(path)
        if pp:
            op["parameters"] = pp + op.get("parameters", [])
        paths.setdefault(path, {})[method] = op

    for epic, phase, perm, path, name, fields, ops, actions in RES:
        props, req, sens = parse_fields(fields)
        full = {"id": {"type": "string", "description": "Identificador opaco"}}
        full.update(props)
        full["created_at"] = {"type": "string", "format": "date-time"}
        full["updated_at"] = {"type": "string", "format": "date-time"}
        sch = {"type": "object", "required": ["id"] + req, "properties": full}
        if sens:
            sch["x-sensitive-fields"] = sens
            sch["description"] = ("Campos sensibles (requieren permiso por campo; se omiten si no se tiene): "
                                  + ", ".join(sens))
        schemas[name] = sch
        if set("CU") & set(ops):
            inp = {k: v for k, v in props.items() if k not in READONLY and (name + "Input" not in INPUT_ONLY or k in INPUT_ONLY[name + "Input"])}
            inp.update(INPUT_EXTRA.get(name + "Input", {}))
            schemas[name + "Input"] = {"type": "object", "properties": inp}
        label = name
        item = path + "/{id}"
        crud_c, crud_i = [], []
        if "L" in ops:
            add(path, "get", {
                "summary": f"Listar {label}",
                "parameters": [ref("parameters/Page"), ref("parameters/PerPage"), ref("parameters/Cursor"),
                               ref("parameters/Sort"), ref("parameters/Filter"), ref("parameters/Q"),
                               ref("parameters/AsOf"), ref("parameters/Fields")],
                "responses": {"200": ok(many(name)), **errs("400", "401", "403", "429", *(("404",) if "{" in path else ()))},
            }, epic, phase, perm + ".view")
            crud_c.append("GET")
        if "C" in ops:
            add(path, "post", {
                "summary": f"Crear {label}",
                "parameters": [ref("parameters/IdempotencyKey")],
                "requestBody": body(ref(f"schemas/{name}Input")),
                "responses": {"201": ok(one(name), "Creado"), **errs("400", "401", "403", "409", "422", "429", *(("404",) if "{" in path else ()))},
            }, epic, phase, perm + ".create")
            crud_c.append("POST")
        if "R" in ops:
            add(item, "get", {
                "summary": f"Ver {label}",
                "parameters": [ref("parameters/AsOf"), ref("parameters/Fields")],
                "responses": {"200": ok(one(name)), **errs("401", "403", "404")},
            }, epic, phase, perm + ".view")
            crud_i.append("GET")
        if "U" in ops:
            add(item, "patch", {
                "summary": f"Actualizar {label}",
                "parameters": [ref("parameters/IfMatch")],
                "requestBody": body(ref(f"schemas/{name}Input")),
                "responses": {"200": ok(one(name)), **errs("400", "401", "403", "404", "409", "422")},
            }, epic, phase, perm + ".update")
            crud_i.append("PATCH")
        if "D" in ops:
            add(item, "delete", {
                "summary": f"Eliminar {label} (pasa a la papelera)",
                "responses": {"204": {"description": "Eliminado"}, **errs("401", "403", "404", "409")},
            }, epic, phase, perm + ".delete")
            crud_i.append("DELETE")
        if crud_c:
            acts = [a for a, m in (("view", "GET"), ("create", "POST")) if m in crud_c]
            rows.append((phase, epic, ", ".join(crud_c), path, perm + "." + brace(acts)))
        if crud_i:
            acts = [a for a, m in (("view", "GET"), ("update", "PATCH"), ("delete", "DELETE")) if m in crud_i]
            rows.append((phase, epic, ", ".join(crud_i), item, perm + "." + brace(acts)))
        acts = actions.split()
        for act in acts:
            add(f"{item}/{act}", "post", {
                "summary": f"Acción «{act}» sobre {label}",
                "description": "Transición explícita; valida la máquina de estados y deja auditoría.",
                "parameters": [ref("parameters/IdempotencyKey")],
                "requestBody": body(ACTION_BODY.get(f"{item}/{act}", ref("schemas/ActionRequest"))),
                "responses": {"200": ok(one(name)), **errs("401", "403", "404", "409", "422")},
            }, epic, phase, perm + "." + act.replace("-", "_"))
        if acts:
            rows.append((phase, epic, "POST", f"{item}/{brace(acts)}",
                         perm + "." + brace([a.replace("-", "_") for a in acts])))

    for epic, phase, method, path, perm, summary, public in EXTRA:
        op = {"summary": summary}
        res = {"201": ok(ref("schemas/GenericEnvelope"), "Creado")} if (method, path) in CREATED else {"200": ok(ref("schemas/GenericEnvelope"))}
        if (method, path) in STATE_ACTIONS:
            # Transición de estado: 409 invalid_transition si el estado actual no la admite (regla 3).
            res.update(errs("409"))
        if (method, path) in CONFLICTS:
            res.update(errs("409"))
        if path.endswith("/download"):
            # Descarga directa del archivo (no es JSON).
            res["200"] = {"description": "Archivo", "content": {"text/csv": {"schema": {"type": "string"}}}}
            if path == "/exports/{id}/download":
                # UI-11 · La exportación sale en CSV, Excel o PDF.
                res["200"] = {"description": "Archivo", "content": {
                    "text/csv": {"schema": {"type": "string"}},
                    "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet": {"schema": {"type": "string", "format": "binary"}},
                    "application/pdf": {"schema": {"type": "string", "format": "binary"}}}}
            res.update(errs("409"))
        if method == "get" and (path.endswith("/proof") or path.endswith("/receipt") or path.endswith("/file") or path.endswith("/document") or path.endswith("/certificate") or path.endswith("/attachments/{attachment_id}")):
            res["200"] = {"description": "Archivo", "content": {m: {"schema": {"type": "string", "format": "binary"}} for m in ("application/pdf", "image/png", "image/jpeg")}}
        if (method, path) == ("get", "/declaration-files/{id}/files/{file_id}/file"):
            # DEC-2 · DEC-3 · DEC-4 · Archivo oficial generado (texto con la codificación de la estructura).
            res["200"] = {"description": "Archivo", "content": {m: {"schema": {"type": "string", "format": "binary"}} for m in ("text/plain", "application/octet-stream")}}
        if (method, path) in (("get", "/payroll-payment-batches/{id}/file"), ("get", "/contractor-payment-batches/{id}/file"), ("get", "/expense-payment-batches/{id}/file")):
            # PER-10 · Archivo bancario del lote (formato por puerto, ADR 0020); 409 si no se generó.
            res["200"] = {"description": "Archivo", "content": {m: {"schema": {"type": "string", "format": "binary"}} for m in ("text/csv", "text/plain", "application/octet-stream")}}
            res.update(errs("409"))
        if (method, path) == ("get", "/imports/{id}/file"):
            # IMP-6 · El archivo original tal como se subió (CSV o Excel); 409 si la importación se descartó.
            res["200"] = {"description": "Archivo", "content": {m: {"schema": {"type": "string", "format": "binary"}} for m in ("text/csv", "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet", "application/octet-stream")}}
            res.update(errs("409"))
        if (path.endswith("/logo") or path.endswith("/photo")) and method == "get":
            res["200"] = {"description": "Imagen", "content": {m: {"schema": {"type": "string", "format": "binary"}} for m in ("image/png", "image/jpeg", "image/webp")}}
        if (method, path) in QUERY:
            op["parameters"] = QUERY[(method, path)]
            res.update(errs("400"))
        if (method, path) in GET_RULES:
            res.update(errs("422"))
        if (method, path) in UPSTREAM:
            res.update(errs("503"))
        if method in ("post", "put", "patch"):
            op["requestBody"] = body(ref("schemas/GenericInput"))
            if method == "post":
                op["parameters"] = [ref("parameters/IdempotencyKey")]
            res.update(errs("400", "422", "429"))
            if path == "/platform/pension-fund-rates/import":
                op["requestBody"] = {"required": True, "content": {"multipart/form-data": {"schema": {
                    "type": "object", "required": ["file"], "properties": {"file": {"type": "string", "format": "binary"}, "source": {"type": "string"}}}}}}
            if path.endswith("/logo") or path.endswith("/photo") or path in ("/courses/{id}/lessons/{lesson_id}/file", "/training-sessions/{id}/evidence", "/sst/incidents/{id}/files", "/sst/corrective-actions/{id}/evidence", "/sst/medical-exams/{id}/file", "/expense-reports/{id}/items/{item_id}/receipt"):
                op["requestBody"] = {"required": True, "content": {"multipart/form-data": {"schema": {
                    "type": "object", "required": ["file"], "properties": {"file": {"type": "string", "format": "binary"}}}}}}
            if path.endswith("/register-signature"):
                op["requestBody"] = {"required": True, "content": {"multipart/form-data": {"schema": {
                    "type": "object", "required": ["file", "signed_on"], "properties": {
                        "file": {"type": "string", "format": "binary"},
                        "signed_on": {"type": "string", "format": "date"},
                        "origin": {"type": "string", "enum": ["physical_scan", "electronic"]}}}}}}
            if path == "/documents" and method == "post":
                op["requestBody"] = {"required": True, "content": {"multipart/form-data": {"schema": {
                    "type": "object", "required": ["file", "category_id", "title"], "properties": {
                        "file": {"type": "string", "format": "binary"},
                        "category_id": {"type": "string", "format": "uuid"},
                        "title": {"type": "string"},
                        "description": {"type": "string"},
                        "employment_id": {"type": "string", "format": "uuid"},
                        "legal_entity_id": {"type": "string", "format": "uuid"},
                        "issued_on": {"type": "string", "format": "date"},
                        "expires_on": {"type": "string", "format": "date"},
                        "classification": {"type": "string", "enum": ["public", "internal", "confidential", "restricted"]},
                        "visible_to_employee": {"type": "boolean"},
                        "responsible_user_id": {"type": "string", "format": "uuid"}}}}}}
            if path == "/documents/{id}/versions":
                op["requestBody"] = {"required": True, "content": {"multipart/form-data": {"schema": {
                    "type": "object", "required": ["file"], "properties": {
                        "file": {"type": "string", "format": "binary"},
                        "issued_on": {"type": "string", "format": "date"},
                        "expires_on": {"type": "string", "format": "date"},
                        "notes": {"type": "string"}}}}}}
            if path == "/document-requests/{id}/submit":
                op["requestBody"] = {"required": True, "content": {"multipart/form-data": {"schema": {
                    "type": "object", "required": ["file"], "properties": {
                        "file": {"type": "string", "format": "binary"},
                        "issued_on": {"type": "string", "format": "date"},
                        "expires_on": {"type": "string", "format": "date"}}}}}}
            if path == "/tickets/{id}/messages":
                op["requestBody"] = {"required": True, "content": {"multipart/form-data": {"schema": {
                    "type": "object", "required": ["body"], "properties": {
                        "body": {"type": "string"}, "file": {"type": "string", "format": "binary"},
                        "is_internal_note": {"type": "boolean"},
                        "kb_article_id": {"type": "string", "format": "uuid", "description": "HSD-6 · Artículo que se inserta en la respuesta (visible para el solicitante)"}}}}}}
            if path == "/absences/{id}/attachments":
                op["requestBody"] = {"required": True, "content": {"multipart/form-data": {"schema": {
                    "type": "object", "required": ["file"], "properties": {"file": {"type": "string", "format": "binary"}, "label": {"type": "string"}}}}}}
            if path == "/punch-devices/{id}/punch-file":
                op["requestBody"] = {"required": True, "content": {"multipart/form-data": {"schema": {
                    "type": "object", "required": ["file"], "properties": {"file": {"type": "string", "format": "binary"}}}}}}
            if path == "/integrations/biometric/{device_id}/punches":
                op["requestBody"] = {"required": True, "content": {
                    "application/json": {"schema": {"type": "object", "required": ["punches"], "properties": {"punches": {"type": "array", "items": {
                        "type": "object", "required": ["device_user_id", "punched_at"], "properties": {
                            "device_user_id": {"type": "string"}, "punched_at": {"type": "string", "description": "ISO 8601; sin zona = hora local del reloj"},
                            "kind": {"type": "string", "enum": ["in", "out", "break_start", "break_end"], "nullable": True}}}}}}},
                    "multipart/form-data": {"schema": {"type": "object", "required": ["file"], "properties": {"file": {"type": "string", "format": "binary"}}}}}}
            if path.endswith("/proof"):
                op["requestBody"] = {"required": True, "content": {"multipart/form-data": {"schema": {
                    "type": "object", "required": ["file"], "properties": {"file": {"type": "string", "format": "binary"}}}}}}
            if path.endswith("/life-insurance-declarations"):
                op["requestBody"] = {"required": True, "content": {"multipart/form-data": {"schema": {
                    "type": "object", "required": ["beneficiaries", "signed_on", "file"], "properties": {
                        "beneficiaries": {"type": "string", "description": "JSON: [{full_name, document_number?, relationship, percentage}] que suman 100"},
                        "signed_on": {"type": "string", "format": "date"},
                        "file": {"type": "string", "format": "binary"}}}}}}
        if (method, path) == ("post", "/mcp"):
            # API-5 · Cuerpo y respuesta JSON-RPC 2.0 (no el sobre {data}); un lote es una lista de mensajes.
            rpc = {"type": "object", "required": ["jsonrpc"], "properties": {
                "jsonrpc": {"type": "string", "enum": ["2.0"]}, "id": {"nullable": True},
                "method": {"type": "string"}, "params": {"type": "object", "additionalProperties": True},
                "result": {"nullable": True}, "error": {"type": "object", "nullable": True, "properties": {"code": {"type": "integer"}, "message": {"type": "string"}}}}}
            op["requestBody"] = {"required": True, "content": {"application/json": {"schema": {"oneOf": [rpc, {"type": "array", "items": rpc}]}}}}
            res["200"] = ok({"oneOf": [rpc, {"type": "array", "items": rpc}]})
            res["202"] = {"description": "Solo notificaciones: aceptadas, sin cuerpo"}
        if (method, path) == ("get", "/public/developer/openapi"):
            res["200"] = {"description": "Contrato OpenAPI", "content": {"application/yaml": {"schema": {"type": "string"}}}}
        if not public:
            res.update(errs("401", "403"))
        elif path.startswith("/kiosk/") or path.startswith("/integrations/biometric/"):
            # ASI-4 · ASI-7 · Credencial del dispositivo (401), dispositivo deshabilitado o módulo apagado (403).
            res.update(errs("401", "403"))
        elif path.startswith("/preboarding/"):
            # ONB-1 · Sesión del expediente vencida o ausente (401) y módulo de onboarding apagado (403).
            res.update(errs("401", "403"))
        elif path.startswith("/webhooks/"):
            # Webhook de un proveedor: 401 si la firma no es válida.
            res.update(errs("401"))
        # La consola SaaS responde 404 desde el host de una organización (SAS-1).
        # ESS: ?employment_id que no es propio responde 404 (RN-ESS-01); también al pedir una constancia.
        # PRI-2 · El formulario público de derechos no existe sin organización o sin el módulo (404); WLB-1 · logotipo no cargado (404).
        if "{" in path or path.startswith("/platform/") or path.startswith("/public/privacy-requests") or path == "/public/branding/logo" or path in ("/me/home", "/me/employment", "/certificate-types", "/certificate-requests"):
            res.update(errs("404"))
        op["responses"] = dict(sorted(res.items()))
        p = None if perm in (None, "-") else perm
        add(path, method, op, epic, phase, p, public)
        shown = "público" if public else (perm if p else "sesión")
        rows.append((phase, epic, method.upper(), path, shown))

    for (m, pth), (rq, props) in MULTIPART.items():
        paths[pth][m]["requestBody"] = {"required": True, "content": {"multipart/form-data": {"schema": {"type": "object", **({"required": rq} if rq else {}), "properties": props}}}}

    err_resp = lambda d: {"description": d, "content": {"application/json": {"schema": ref("schemas/Error")}}}
    spec = {
        "openapi": "3.0.3",
        "info": {
            "title": "GestiaHR API", "version": "1.0.0",
            "description": (
                "Contrato de la API REST de GestiaHR. Generado por kit/tools/gen_openapi.py; no editar a mano.\n\n"
                "Extensiones: `x-permission` (permiso exigido; `authenticated` = basta la sesión, "
                "`public` = sin autenticación, `platform` = basta la sesión de la consola SaaS) y `x-phase` (fase en la que se construye). "
                "Los campos listados en `x-sensitive-fields` solo se devuelven con permiso por campo."),
        },
        "servers": [{"url": "https://{tenant}.example.test/api/v1", "variables": {"tenant": {"default": "demo"}}}],
        "security": [{"sessionCookie": []}, {"bearerToken": []}],
        "tags": [{"name": k, "description": v} for k, v in EPICS.items()],
        "paths": dict(sorted(paths.items())),
        "components": {
            "securitySchemes": {
                "sessionCookie": {"type": "apiKey", "in": "cookie", "name": "gestia_session",
                                  "description": "Sesión web (cookie HttpOnly + cabecera X-XSRF-TOKEN en escrituras)."},
                "bearerToken": {"type": "http", "scheme": "bearer",
                                "description": "Token personal o de integración con scopes."},
            },
            "parameters": {
                "Page": {"name": "page", "in": "query", "schema": {"type": "integer", "minimum": 1, "default": 1}},
                "PerPage": {"name": "per_page", "in": "query", "schema": {"type": "integer", "minimum": 1, "maximum": 100, "default": 25}},
                "Cursor": {"name": "cursor", "in": "query", "description": "Cursor opaco; sustituye a page en colecciones de solo inserción.", "schema": {"type": "string"}},
                "Sort": {"name": "sort", "in": "query", "description": "Campos separados por coma; prefijo - para descendente.", "schema": {"type": "string"}},
                "Filter": {"name": "filter", "in": "query", "style": "deepObject", "explode": True,
                           "description": "filter[campo]=valor, filter[campo][gte]=valor. Operadores: eq, ne, in, gte, lte, like, null.",
                           "schema": {"type": "object", "additionalProperties": True}},
                "Q": {"name": "q", "in": "query", "description": "Búsqueda de texto sobre los campos indexados del recurso.", "schema": {"type": "string"}},
                "AsOf": {"name": "as_of", "in": "query", "description": "Fecha de vigencia con la que se resuelven los datos (por defecto hoy en la zona horaria de la empresa).", "schema": {"type": "string", "format": "date"}},
                "Fields": {"name": "fields", "in": "query", "description": "Lista de campos a devolver.", "schema": {"type": "string"}},
                "IdempotencyKey": {"name": "Idempotency-Key", "in": "header", "description": "Clave única por intento lógico; repetirla devuelve la respuesta original.", "schema": {"type": "string", "maxLength": 64}},
                "IfMatch": {"name": "If-Match", "in": "header", "description": "Versión del registro (ETag) para control de concurrencia.", "schema": {"type": "string"}},
            },
            "responses": {
                "BadRequest": err_resp("Solicitud mal formada"),
                "Unauthorized": err_resp("No autenticado"),
                "Forbidden": err_resp("Sin permiso, fuera de alcance o módulo no contratado"),
                "NotFound": err_resp("No existe en esta organización"),
                "Conflict": err_resp("Conflicto: transición inválida, versión desactualizada o duplicado"),
                "Unprocessable": err_resp("Validación de datos o regla de negocio"),
                "TooManyRequests": err_resp("Límite de solicitudes superado"),
                "UpstreamUnavailable": err_resp("Un servicio externo requerido no responde (upstream_unavailable)"),
            },
            "schemas": {
                "Error": {"type": "object", "required": ["error"], "properties": {"error": {
                    "type": "object", "required": ["code", "message", "request_id"], "properties": {
                        "code": {"type": "string", "example": "validation_failed"},
                        "message": {"type": "string", "description": "Texto traducido al idioma del usuario"},
                        "request_id": {"type": "string"},
                        "details": {"type": "array", "items": {"type": "object", "properties": {
                            "field": {"type": "string"}, "rule": {"type": "string"}, "message": {"type": "string"}}}},
                        "meta": {"type": "object", "additionalProperties": True}}}}},
                "PageMeta": {"type": "object", "properties": {
                    "page": {"type": "integer"}, "per_page": {"type": "integer"},
                    "total": {"type": "integer", "nullable": True},
                    "next_cursor": {"type": "string", "nullable": True},
                    "as_of": {"type": "string", "format": "date"}}},
                "Money": {"type": "object", "required": ["amount", "currency"], "properties": {
                    "amount": {"type": "string", "description": "Decimal como texto, sin pérdida", "example": "3500.00"},
                    "currency": {"type": "string", "description": "ISO 4217", "example": "PEN"}}},
                "ActionRequest": {"type": "object", "additionalProperties": True, "properties": {
                    "comment": {"type": "string"}, "effective_on": {"type": "string", "format": "date"},
                    "reason": {"type": "string"}}},
                "GenericInput": {"type": "object", "additionalProperties": True},
                "GenericEnvelope": {"type": "object", "required": ["data"], "properties": {
                    "data": {}, "meta": {"type": "object", "additionalProperties": True}}},
                **dict(sorted(schemas.items())),
            },
        },
    }
    return spec, rows


def brace(items):
    return items[0] if len(items) == 1 else "{" + ",".join(items) + "}"


def table(rows):
    out = []
    order = list(EPICS)
    rows = sorted(rows, key=lambda r: (r[0], order.index(r[1])))
    cur = None
    for phase, epic, method, path, perm in rows:
        if (phase, epic) != cur:
            if cur is None or cur[0] != phase:
                out.append(f"\n### Fase {phase} · {PHASES[phase]}\n")
            out.append(f"\n**{epic} · {EPICS[epic]}**\n")
            out.append("| Método | Ruta | Permiso | Fase |")
            out.append("|---|---|---|---|")
            cur = (phase, epic)
        perm_md = "sesión" if perm == "sesión" else ("público" if perm == "público" else f"`{perm}`")
        out.append(f"| {method} | `{path}` | {perm_md} | {phase} |")
    return "\n".join(out) + "\n"


def validate():
    from openapi_spec_validator import validate as v
    spec = yaml.safe_load(OUT.read_text(encoding="utf-8"))
    v(spec)
    n_paths = len(spec["paths"])
    n_ops = sum(1 for p in spec["paths"].values() for m in p if m in ("get", "post", "put", "patch", "delete"))
    missing = [f"{m.upper()} {p}" for p, it in spec["paths"].items() for m, o in it.items()
               if "x-permission" not in o or "x-phase" not in o]
    assert not missing, missing
    epics = {o["tags"][0] for it in spec["paths"].values() for o in it.values()}
    print(f"OpenAPI válido: {n_paths} rutas, {n_ops} operaciones, {len(spec['components']['schemas'])} esquemas, "
          f"{len(epics)} épicas con endpoints")
    sin = sorted(set(EPICS) - epics)
    print("Épicas sin endpoints propios:", ", ".join(sin) if sin else "ninguna")


def main():
    if "--check" not in sys.argv:
        spec, rows = build()
        OUT.parent.mkdir(parents=True, exist_ok=True)
        OUT.write_text(yaml.safe_dump(spec, sort_keys=False, allow_unicode=True, width=120), encoding="utf-8")
        if DOC.exists():
            txt = DOC.read_text(encoding="utf-8")
            a, b = "<!-- ENDPOINTS:INICIO -->", "<!-- ENDPOINTS:FIN -->"
            if a in txt and b in txt:
                txt = txt[:txt.index(a) + len(a)] + "\n" + table(rows) + "\n" + txt[txt.index(b):]
                DOC.write_text(txt, encoding="utf-8")
                print("Tabla de endpoints actualizada en docs/08-api.md")
    validate()


if __name__ == "__main__":
    main()
