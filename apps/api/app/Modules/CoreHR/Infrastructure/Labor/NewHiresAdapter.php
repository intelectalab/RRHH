<?php

namespace App\Modules\CoreHR\Infrastructure\Labor;

use App\Modules\CoreHR\Application\BankAccountService;
use App\Modules\CoreHR\Application\EmploymentService;
use App\Modules\CoreHR\Application\PersonalData;
use App\Modules\CoreHR\Infrastructure\Models\Employment;
use App\Modules\CoreHR\Infrastructure\Models\Person;
use App\Shared\Labor\ContractTypeSource;
use App\Shared\Labor\NewHires;
use App\Shared\Setup\CountryPackData;
use App\Shared\Time\LocalDate;
use Illuminate\Support\Facades\DB;

/**
 * ONB-2 · Alta y datos del pre-ingreso hacia la ficha con los mismos casos de uso que la ficha (COL-2, COL-4, COL-8):
 * mismas validaciones, auditoría y eventos. Onboarding no escribe en las tablas de Core HR.
 */
final class NewHiresAdapter implements NewHires
{
    public function __construct(
        private readonly EmploymentService $employments,
        private readonly PersonalData $personal,
        private readonly BankAccountService $accounts,
        private readonly ContractTypeSource $contractTypes,
    ) {}

    public function hire(array $input, ?string $userId, bool $canSetSalary): array
    {
        $this->contractTypes->ensureCountryTypes();
        $employment = $this->employments->hire($input, $userId, $canSetSalary);

        return ['employment_id' => (string) $employment->id, 'person_id' => (string) $employment->person_id];
    }

    public function applyIntake(string $employmentId, array $data, string $userId): array
    {
        $employment = Employment::query()->findOrFail($employmentId);
        $person = Person::query()->findOrFail($employment->person_id);
        $applied = [];
        if (! empty($data['address']) && is_string($data['address']['address'] ?? null)) {
            $this->personal->addAddress($person, ['kind' => 'home', 'address' => $data['address']['address'],
                'district_code' => $data['address']['district_code'] ?? null, 'country_code' => $data['address']['country_code'] ?? CountryPackData::tenantCountry(),
                'valid_from' => $employment->hire_date->toDateString()]);
            $applied[] = 'address';
        }
        if (! empty($data['emergency_contact']) && is_string($data['emergency_contact']['full_name'] ?? null)) {
            $this->personal->addContact($person, ['full_name' => $data['emergency_contact']['full_name'],
                'relationship' => $data['emergency_contact']['relationship'] ?? null, 'phone' => (string) ($data['emergency_contact']['phone'] ?? '')]);
            $applied[] = 'emergency_contact';
        }
        if (! empty($data['bank_account']) && is_string($data['bank_account']['account_number'] ?? null)) {
            $from = max($employment->hire_date->toDateString(), LocalDate::string());
            $this->accounts->request($employment, $data['bank_account'] + ['purpose' => 'salary', 'valid_from' => $from], $userId);
            $applied[] = 'bank_account';
        }

        return $applied;
    }

    public function userOfEmployment(string $employmentId): ?string
    {
        $personId = DB::table('employments')->where('id', $employmentId)->value('person_id');
        if (! is_string($personId)) {
            return null;
        }
        $user = DB::table('users')->where('person_id', $personId)->whereNull('deleted_at')->whereIn('status', ['active', 'invited'])->value('id');

        return is_string($user) ? $user : null;
    }
}
