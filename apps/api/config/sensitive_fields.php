<?php

/*
 * SEG-9 · Campos sensibles por esquema del contrato (x-sensitive-fields de api/openapi.yaml)
 * y el permiso que exige su lectura, según kit/docs/07-permisos-y-roles.md §2.
 *
 * esquema => [campo => [permiso de lectura, categoría del registro de accesos]]
 * Categorías: salary, health, complaint, disciplinary, biometric, bank_account,
 * identity_document, union, other.
 *
 * SensitiveFieldsContractTest falla si un campo sensible del contrato no está aquí
 * o si el permiso no existe en el catálogo.
 */
return [
    // AUS-2 · RN-AUS-05: en los tipos confidenciales (salud) el motivo y el sustento.
    'Absence' => [
        'medical_reason' => ['time.absences.medical_certificate.view', 'health'],
        'medical_attachments' => ['time.absences.medical_certificate.view', 'health'],
        // AUS-3: el reparto empleador / subsidio revela que es un descanso médico.
        'employer_paid_days' => ['time.absences.medical_certificate.view', 'health'],
        'subsidized_days' => ['time.absences.medical_certificate.view', 'health'],
        'subsidy_status' => ['time.absences.medical_certificate.view', 'health'],
    ],
    // AUS-3 · Certificado médico (CITT o particular): número y diagnóstico (respuesta de /absences/{id}/medical-certificate).
    'AbsenceMedicalCertificate' => [
        'certificate_number' => ['time.absences.medical_certificate.view', 'health'],
        'diagnosis' => ['time.absences.medical_certificate.view', 'health'],
    ],
    // OFF-1 · RN-OFF-05: motivo detallado, marca de recontratable y justificación del despido; el jefe solo ve el tipo de salida.
    'OffboardingProcess' => [
        'reason_code' => ['onboarding.offboardings.exit_reason.view', 'other'],
        'reason_name' => ['onboarding.offboardings.exit_reason.view', 'other'],
        'reason_detail' => ['onboarding.offboardings.exit_reason.view', 'other'],
        'is_rehire_eligible' => ['onboarding.offboardings.exit_reason.view', 'other'],
        'dismissal_justification' => ['onboarding.offboardings.exit_reason.view', 'disciplinary'],
    ],
    // DES-6 · RN-DES-06: resultado de evaluación de otra persona (calificación final y calibrada, y su nivel).
    'ReviewCycleParticipant' => [
        'final_score' => ['performance.reviews.results.view', 'other'],
        'final_rating_label' => ['performance.reviews.results.view', 'other'],
        'calibrated_score' => ['performance.reviews.results.view', 'other'],
        'calibrated_rating_label' => ['performance.reviews.results.view', 'other'],
    ],
    // ASI-3 · Evidencia de una marca de la app (respuesta de /time-punches/{id}/evidence): ubicación y selfie.
    // TSH-4 · RN-TSH-04: el costo de cada persona y su costo por hora (derivados del sueldo).
    'ProjectCost' => [
        'person_cost' => ['time.timesheets.cost.view', 'salary'],
        'hourly_cost' => ['time.timesheets.cost.view', 'salary'],
    ],
    // INT-7 · Resultado de evaluaciones externas y verificaciones de antecedentes del candidato.
    'ExternalAssessment' => ['result' => ['integrations.assessments.view', 'other']],
    'TimePunchEvidence' => [
        'latitude' => ['time.punches.biometric.view', 'biometric'],
        'longitude' => ['time.punches.biometric.view', 'biometric'],
        'accuracy_m' => ['time.punches.biometric.view', 'biometric'],
        'selfie' => ['time.punches.biometric.view', 'biometric'],
    ],
    'Application' => ['expected_salary' => ['recruiting.candidates.salary_expectation.view', 'salary']],
    // ATS-6 · Pretensión salarial del candidato; RN-ATS-11: los ajustes razonables (discapacidad) no los ve el equipo evaluador.
    'Candidate' => [
        'salary_expectation' => ['recruiting.candidates.salary_expectation.view', 'salary'],
        'accommodation_needs' => ['recruiting.candidates.anonymize', 'health'],
    ],
    'Benefit' => ['cost' => ['benefits.benefits.cost.view', 'salary']],
    'BenefitRun' => ['totals' => ['payroll.benefit_runs.view', 'salary']],
    'Compensation' => [
        'base_salary' => ['people.employments.salary.view', 'salary'],
        'components' => ['people.employments.salary.view', 'salary'],
    ],
    'CompensationChange' => [
        'base_salary' => ['people.employments.salary.view', 'salary'],
        'components' => ['people.employments.salary.view', 'salary'],
        'previous_salary' => ['people.employments.salary.view', 'salary'],
    ],
    'CompensationCycle' => ['budget' => ['compensation.cycles.view', 'salary']],
    // BNF-1 · BNF-3 · Costo del beneficio para la empresa (por persona): solo con el permiso de costo.
    'Benefit' => ['cost_employer' => ['benefits.benefits.cost.view', 'other']],
    'BenefitEnrollment' => ['cost_employer' => ['benefits.benefits.cost.view', 'other']],
    // ACT-1 · Valor de compra de los activos: solo con el permiso de valor (administración y contabilidad).
    'Asset' => ['purchase_value' => ['assets.assets.value.view', 'other']],
    'CompensationProposal' => [
        'current' => ['compensation.proposals.view', 'salary'],
        'proposed' => ['compensation.proposals.view', 'salary'],
        // COM-3 · COM-4: la posición en banda revela el sueldo; el desempeño, el resultado de la evaluación.
        'compa_ratio' => ['compensation.proposals.view', 'salary'],
        'performance_score' => ['compensation.proposals.view', 'other'],
    ],
    // CON-3: sueldo pactado en una adenda de remuneración.
    'ContractAddendum' => ['salary_change' => ['people.employments.salary.view', 'salary']],
    'ComplianceLedgerEntry' => ['payload' => ['compliance.ledger.view', 'other']],
    'Contractor' => ['fee' => ['payroll.contractors.fees.view', 'salary']],
    'ContractorEngagement' => ['fee' => ['payroll.contractors.fees.view', 'salary']],
    'ContractorInvoice' => [
        'gross' => ['payroll.contractors.fees.view', 'salary'],
        'withholding' => ['payroll.contractors.fees.view', 'salary'],
        'net' => ['payroll.contractors.fees.view', 'salary'],
    ],
    // DIS-1 a DIS-4 · RN-DIS-04 · Hechos, descargos, decisión, medida y bitácora solo con permiso disciplinario.
    'DisciplinaryCase' => [
        'facts' => ['discipline.cases.view', 'disciplinary'],
        'source_conclusion' => ['discipline.cases.view', 'disciplinary'],
        'statement' => ['discipline.cases.view', 'disciplinary'],
        'decision' => ['discipline.cases.view', 'disciplinary'],
        'measure' => ['discipline.cases.view', 'disciplinary'],
        'events' => ['discipline.cases.view', 'disciplinary'],
    ],
    'Employment' => ['base_salary' => ['people.employments.salary.view', 'salary']],
    'ExternalIncomeDeclaration' => [
        'gross_income' => ['payroll.external_income_declarations.view', 'salary'],
        'exempt_income' => ['payroll.external_income_declarations.view', 'salary'],
        'tax_withheld' => ['payroll.external_income_declarations.view', 'salary'],
        'monthly_detail' => ['payroll.external_income_declarations.view', 'salary'],
    ],
    'WithholdingCertificate' => [
        'total_income' => ['payroll.fifth_category_ledger.view', 'salary'],
        'external_income' => ['payroll.fifth_category_ledger.view', 'salary'],
        'annual_tax' => ['payroll.fifth_category_ledger.view', 'salary'],
        'total_withheld' => ['payroll.fifth_category_ledger.view', 'salary'],
        'refunded_amount' => ['payroll.fifth_category_ledger.view', 'salary'],
    ],
    'FifthCategoryLedgerEntry' => [
        'gross_annual_income' => ['payroll.fifth_category_ledger.view', 'salary'],
        'net_annual_income' => ['payroll.fifth_category_ledger.view', 'salary'],
        'annual_tax' => ['payroll.fifth_category_ledger.view', 'salary'],
        'ordinary_withholding' => ['payroll.fifth_category_ledger.view', 'salary'],
        'additional_withholding' => ['payroll.fifth_category_ledger.view', 'salary'],
        'withholding_amount' => ['payroll.fifth_category_ledger.view', 'salary'],
    ],
    // PER-12 · Acumulados del ejercicio traídos del sistema anterior.
    'PayrollOpeningBalance' => ['amount' => ['payroll.results.view', 'salary']],
    // PER-13 · Diferencias de la planilla en paralelo por trabajador y concepto.
    'PayrollParallelDifference' => [
        'legacy_amount' => ['payroll.results.view', 'salary'],
        'product_amount' => ['payroll.results.view', 'salary'],
        'difference' => ['payroll.results.view', 'salary'],
    ],
    // PER-11 · Resumen del ejercicio del libro de quinta (retención por mes, acumulado y conciliación).
    'FifthCategorySummary' => [
        'months' => ['payroll.fifth_category_ledger.view', 'salary'],
        'accumulated' => ['payroll.fifth_category_ledger.view', 'salary'],
        'opening' => ['payroll.fifth_category_ledger.view', 'salary'],
        'closed_payslips' => ['payroll.fifth_category_ledger.view', 'salary'],
        'closed_ledger' => ['payroll.fifth_category_ledger.view', 'salary'],
    ],
    'FifthCategoryRefund' => [
        'amount' => ['payroll.fifth_category_refunds.view', 'salary'],
        'compensated_amount' => ['payroll.fifth_category_refunds.view', 'salary'],
        'balance' => ['payroll.fifth_category_refunds.view', 'salary'],
        'compensations' => ['payroll.fifth_category_refunds.view', 'salary'],
    ],
    // DEN-4 · DEN-5 · Contenido del caso para asignados; la identidad del denunciante y de los mencionados, con su permiso.
    'Grievance' => [
        'description' => ['grievances.cases.view', 'complaint'],
        'location' => ['grievances.cases.view', 'complaint'],
        'report' => ['grievances.cases.view', 'complaint'],
        'decision' => ['grievances.cases.view', 'complaint'],
        'resolution' => ['grievances.cases.view', 'complaint'],
        'dismissal_reason' => ['grievances.cases.view', 'complaint'],
        'protection_measures' => ['grievances.cases.view', 'complaint'],
        'events' => ['grievances.cases.view', 'complaint'],
        'attachments' => ['grievances.cases.view', 'complaint'],
        'involved_people' => ['grievances.cases.identity.view', 'complaint'],
        'reporter' => ['grievances.cases.identity.view', 'complaint'],
    ],
    'JobRequisition' => ['salary_range' => ['people.employments.salary.view', 'salary']],
    // ENT-4 · El monto de la oferta, la banda y la carta (que lo contiene) solo con permiso del monto.
    'Offer' => [
        'salary' => ['recruiting.offers.amount.view', 'salary'],
        'salary_band' => ['recruiting.offers.amount.view', 'salary'],
        'document_body' => ['recruiting.offers.amount.view', 'salary'],
    ],
    'Loan' => [
        'principal' => ['payroll.loans.view', 'salary'],
        'schedule' => ['payroll.loans.view', 'salary'],
        'balance' => ['payroll.loans.view', 'salary'],
    ],
    // SST-5 · RN-SST-04: aptitud y restricciones con el permiso de aptitud; el resultado y el detalle clínico solo
    // con el permiso del médico ocupacional. Cada lectura queda en data_access_logs.
    'MedicalExam' => [
        'aptitude' => ['sst.medical_exams.view_fitness', 'health'],
        'restrictions' => ['sst.medical_exams.view_fitness', 'health'],
        'results_file_id' => ['sst.medical_exams.view', 'health'],
        'clinical_notes' => ['sst.medical_exams.view', 'health'],
    ],
    'PayrollPeriod' => ['totals' => ['payroll.results.view', 'salary']],
    // NOM-5 · Banco de pruebas: montos, sueldo del contexto y traza solo con el permiso de resultados.
    'PayrollTestBench' => [
        'lines' => ['payroll.results.view', 'salary'],
        'totals' => ['payroll.results.view', 'salary'],
        'context' => ['payroll.results.view', 'salary'],
    ],
    // NOM-6 · NOM-8 · Resultado por relación de una corrida, líneas con su explicación y diferencias retroactivas.
    'PayrollRunEmployment' => [
        'totals' => ['payroll.results.view', 'salary'],
    ],
    'PayrollRunLine' => [
        'amount' => ['payroll.results.view', 'salary'],
        'explanation' => ['payroll.results.trace.view', 'salary'],
    ],
    'PayrollRetroactive' => [
        'differences' => ['payroll.results.view', 'salary'],
    ],
    'PayrollResult' => [
        'earnings' => ['payroll.results.view', 'salary'],
        'deductions' => ['payroll.results.view', 'salary'],
        'employer_contributions' => ['payroll.results.view', 'salary'],
        'net' => ['payroll.results.view', 'salary'],
        'lines' => ['payroll.results.view', 'salary'],
        'trace' => ['payroll.results.trace.view', 'salary'],
    ],
    // BOL-1 · RN-BOL-06 · Montos y líneas de la boleta: solo con ver resultados de planilla.
    'Payslip' => [
        'gross' => ['payroll.results.view', 'salary'],
        'deductions' => ['payroll.results.view', 'salary'],
        'net' => ['payroll.results.view', 'salary'],
        'employer_contributions' => ['payroll.results.view', 'salary'],
        'lines' => ['payroll.results.view', 'salary'],
    ],
    // COL-6 · Derechohabientes: datos de terceros (el recurso exige people.dependents.view).
    'Dependent' => [
        'document_number' => ['people.people.personal_data.view', 'identity_document'],
        'birth_date' => ['people.people.personal_data.view', 'other'],
        'has_disability' => ['people.people.health_data.view', 'health'],
    ],
    // COL-7 · Código de afiliado (CUSPP) y beneficiarios de Vida Ley (esquema genérico en el contrato).
    'PensionAffiliation' => ['affiliate_code' => ['people.people.personal_data.view', 'identity_document']],
    'LifeInsuranceDeclaration' => ['beneficiaries' => ['people.people.personal_data.view', 'other']],
    // COL-8 · RN-COL-11: número y código interbancario; sin el permiso viajan solo los últimos dígitos.
    'BankAccount' => [
        'account_number' => ['people.people.bank_account.view', 'bank_account'],
        'interbank_code' => ['people.people.bank_account.view', 'bank_account'],
    ],
    'Person' => [
        'document_number' => ['people.people.personal_data.view', 'identity_document'],
        'birth_date' => ['people.people.personal_data.view', 'other'],
        'sex' => ['people.people.personal_data.view', 'other'],
        'marital_status' => ['people.people.personal_data.view', 'other'],
        'personal_email' => ['people.people.personal_data.view', 'other'],
        'mobile_phone' => ['people.people.personal_data.view', 'other'],
    ],
    // COL-4 · Datos personales de la persona (respuestas de /people/{id}/addresses, /emergency-contacts y
    // /sensitive-data, esquema genérico en el contrato): cada lectura queda en el registro de accesos.
    'PersonAddress' => [
        'address' => ['people.people.personal_data.view', 'other'],
        'district_code' => ['people.people.personal_data.view', 'other'],
    ],
    'EmergencyContact' => [
        'full_name' => ['people.people.personal_data.view', 'other'],
        'phone' => ['people.people.personal_data.view', 'other'],
    ],
    'PersonSensitiveData' => [
        'disability' => ['people.people.health_data.view', 'health'],
        'blood_type' => ['people.people.health_data.view', 'health'],
    ],
    'Position' => ['budget' => ['org.positions.budget.view', 'salary']],
    // POS-3 · POS-4 (respuestas de /position-requests y /headcount*, esquema genérico en el contrato).
    'PositionRequest' => ['estimated_cost' => ['org.positions.budget.view', 'salary']],
    'HeadcountScenario' => ['projected_cost' => ['org.positions.budget.view', 'salary']],
    'HeadcountBudget' => ['monthly_cost' => ['org.positions.budget.view', 'salary']],
    'HeadcountUnit' => [
        'projected_cost' => ['org.positions.budget.view', 'salary'],
        'budgeted_cost' => ['org.positions.budget.view', 'salary'],
        'deviation_cost' => ['org.positions.budget.view', 'salary'],
    ],
    // POS-7 · Nodo del organigrama por posiciones (/positions/org-chart).
    'PositionChartNode' => ['branch_projected_cost' => ['org.positions.budget.view', 'salary']],
    'HeadcountPosition' => [
        'base_cost' => ['org.positions.budget.view', 'salary'],
        'projected_cost' => ['org.positions.budget.view', 'salary'],
    ],
    // PRV-1 · Montos por trabajador: permiso de sueldos (sin él solo viajan los totales por tipo de la corrida).
    'Provision' => [
        'amount' => ['people.employments.salary.view', 'salary'],
        'accumulated_amount' => ['people.employments.salary.view', 'salary'],
        'previous_accumulated' => ['people.employments.salary.view', 'salary'],
        'paid_amount' => ['people.employments.salary.view', 'salary'],
        'adjustment_amount' => ['people.employments.salary.view', 'salary'],
    ],
    'RegistryProfile' => [
        'has_disability' => ['people.people.health_data.view', 'health'],
        'is_unionized' => ['unions.memberships.view', 'union'],
        'initial_basic_remuneration' => ['people.employments.salary.view', 'salary'],
    ],
    'SalaryAdvance' => [
        'amount' => ['payroll.salary_advances.view', 'salary'],
        'accrued_basis' => ['payroll.salary_advances.view', 'salary'],
    ],
    'SalaryBand' => [
        'min' => ['compensation.bands.view', 'salary'],
        'mid' => ['compensation.bands.view', 'salary'],
        'max' => ['compensation.bands.view', 'salary'],
    ],
    'Settlement' => [
        'lines' => ['payroll.settlements.view', 'salary'],
        'total' => ['payroll.settlements.view', 'salary'],
        'totals' => ['payroll.settlements.view', 'salary'],
    ],
    // SST-1 · La descripción de la lesión es dato de salud (permiso del médico ocupacional).
    'SstIncident' => ['injury_details' => ['sst.medical_exams.view', 'health']],
    'SuccessionPlan' => ['successors' => ['careers.succession_plans.view', 'other']],
    // CAR-7 · Foto de la sesión cerrada: 9-box, sucesión y planes tal como estaban.
    'TalentReview' => ['snapshot' => ['careers.talent_reviews.view', 'other']],
    'UnionMembership' => [
        'union_id' => ['unions.memberships.view', 'union'],
        'employment_id' => ['unions.memberships.view', 'union'],
    ],
    // HIS-5: sueldo antes y después en la línea de tiempo laboral.
    'TimelineEvent' => ['salary' => ['people.employments.salary.view', 'salary']],
];
