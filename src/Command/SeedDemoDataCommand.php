<?php

namespace App\Command;

use App\Entity\Company;
use App\Entity\CompanyModule;
use App\Entity\Driver;
use App\Entity\FleetDocument;
use App\Entity\Notification;
use App\Entity\User;
use App\Entity\UserNotification;
use App\Entity\Vehicle;
use App\Entity\VehicleExpense;
use App\Entity\VehicleFuelEntry;
use App\Entity\VehicleServiceRecord;
use App\Enum\Module;
use App\Enum\VehicleExpenseType;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

#[AsCommand(name: 'app:seed-demo-data', description: 'Popunjava razvojnu bazu demonstracijskim podacima.')]
final class SeedDemoDataCommand extends Command
{
    private const DEMO_EMAIL = 'demo@vozimisko.ba';
    private const ADMIN_EMAIL = 'admin@vozimisko.ba';
    private const PASSWORD = 'Demo123!';
    private const TERMS_VERSION = '2026-10-29';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserRepository $userRepository,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly KernelInterface $kernel,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if ($this->kernel->getEnvironment() !== 'dev') {
            $io->error('Ova komanda se smije pokrenuti samo u razvojnom okruzenju.');

            return Command::FAILURE;
        }

        if ($this->userRepository->findOneBy(['email' => self::DEMO_EMAIL]) instanceof User) {
            $io->warning('Demo podaci vec postoje. Baza nije mijenjana.');

            return Command::SUCCESS;
        }

        $company = (new Company())
            ->setName('Demo Transport d.o.o.')
            ->setStatus('active')
            ->setVehicleLimit(10)
            ->setDriverLimit(10)
            ->setDocumentLimit(30);
        $this->entityManager->persist($company);

        foreach (Module::cases() as $module) {
            $this->entityManager->persist(CompanyModule::forCompany($company, $module)->setEnabled(true));
        }

        $companyAdmin = $this->createUser(
            self::DEMO_EMAIL,
            'Demo',
            'Korisnik',
            ['ROLE_COMPANY_ADMIN'],
            $company,
        );
        $this->createUser(
            self::ADMIN_EMAIL,
            'Super',
            'Admin',
            ['ROLE_SUPER_ADMIN'],
        );

        $vehicles = [
            $this->createVehicle($company, 'T96-O-759', 'WVWZZZ1KZAW000001', 'Volkswagen', 'Passat', 2019, 148200, 103, 1968),
            $this->createVehicle($company, 'A12-K-345', 'WDB9634031L000002', 'Mercedes-Benz', 'Actros', 2021, 287400, 330, 12809),
            $this->createVehicle($company, 'E78-M-901', 'TMBJG7NE0M0000003', 'Skoda', 'Octavia', 2020, 96500, 110, 1968),
        ];

        $drivers = [
            $this->createDriver($company, 'Kemal', 'Kapic', '05940660T', '1988-04-12', '2027-05-20', ['B', 'C', 'CE']),
            $this->createDriver($company, 'Minela', 'Prosic', '07124589T', '1996-01-28', '2026-12-15', ['B']),
            $this->createDriver($company, 'Amar', 'Hadzic', '08451237T', '1991-09-03', '2028-03-10', ['B', 'C']),
        ];

        $today = new \DateTimeImmutable('today');
        $documents = [
            $this->createDocument($company, $vehicles[0], null, 'registration', $today->modify('+15 days'), 'REG-001'),
            $this->createDocument($company, $vehicles[1], null, 'periodic_inspection_3_months', $today->modify('+7 days'), 'PT-002'),
            $this->createDocument($company, $vehicles[2], null, 'insurance', $today->modify('+1 day'), 'OSI-003'),
            $this->createDocument($company, null, $drivers[0], 'driving_licence', $today->modify('+45 days'), 'VD-001'),
            $this->createDocument($company, null, $drivers[1], 'medical_certificate', $today->modify('-2 days'), 'LJ-002'),
            $this->createDocument($company, null, $drivers[2], 'driver_card', $today->modify('+90 days'), 'TK-003'),
        ];

        $this->addFuelEntries($company, $vehicles, $today);
        $this->addServices($company, $vehicles, $today);
        $this->addExpenses($company, $vehicles, $today);

        $this->entityManager->flush();
        $this->addNotifications($company, $companyAdmin, $documents);
        $this->entityManager->flush();

        $io->success('Demo baza je popunjena.');
        $io->table(
            ['Pristup', 'Email', 'Lozinka'],
            [
                ['Administrator firme', self::DEMO_EMAIL, self::PASSWORD],
                ['Superadmin', self::ADMIN_EMAIL, self::PASSWORD],
            ],
        );

        return Command::SUCCESS;
    }

    /** @param list<string> $roles */
    private function createUser(string $email, string $firstName, string $lastName, array $roles, ?Company $company = null): User
    {
        $user = (new User())
            ->setCompany($company)
            ->setEmail($email)
            ->setFirstName($firstName)
            ->setLastName($lastName)
            ->setRoles($roles)
            ->setIsActive(true)
            ->recordActivity()
            ->acceptTerms(self::TERMS_VERSION);
        $user->setPassword($this->passwordHasher->hashPassword($user, self::PASSWORD));
        $this->entityManager->persist($user);

        return $user;
    }

    private function createVehicle(Company $company, string $registration, string $vin, string $manufacturer, string $model, int $year, int $mileage, int $power, int $displacement): Vehicle
    {
        $vehicle = (new Vehicle())
            ->setCompany($company)
            ->setRegistrationNumber($registration)
            ->setVin($vin)
            ->setManufacturer($manufacturer)
            ->setModel($model)
            ->setVehicleType($manufacturer === 'Mercedes-Benz' ? 'Teretno vozilo' : 'Putnicko vozilo')
            ->setProductionYear($year)
            ->setRegistrationValidUntil(new \DateTimeImmutable('+10 months'))
            ->setEngineDisplacement($displacement)
            ->setEnginePowerKw($power)
            ->setFuelType('Dizel')
            ->setEuroStandard('EURO 6')
            ->setCurrentMileage($mileage)
            ->setStatus('active');
        $this->entityManager->persist($vehicle);

        return $vehicle;
    }

    /** @param list<string> $categories */
    private function createDriver(Company $company, string $firstName, string $lastName, string $licenceNumber, string $birthDate, string $expiresAt, array $categories): Driver
    {
        $driver = (new Driver())
            ->setCompany($company)
            ->setFirstName($firstName)
            ->setLastName($lastName)
            ->setPhone('+387 61 555 '.random_int(100, 999))
            ->setEmail(mb_strtolower($firstName.'.'.$lastName).'@example.test')
            ->setLicenceNumber($licenceNumber)
            ->setBirthDate(new \DateTimeImmutable($birthDate))
            ->setBirthPlace('Sarajevo')
            ->setLicenceIssuedAt(new \DateTimeImmutable('-4 years'))
            ->setLicenceExpiresAt(new \DateTimeImmutable($expiresAt))
            ->setLicenceIssuedBy('MUP KS')
            ->setResidenceMunicipality('Sarajevo')
            ->setLicenceCategories($categories)
            ->setStatus('active');
        $this->entityManager->persist($driver);

        return $driver;
    }

    private function createDocument(Company $company, ?Vehicle $vehicle, ?Driver $driver, string $type, \DateTimeImmutable $validUntil, string $number): FleetDocument
    {
        $document = (new FleetDocument())
            ->setCompany($company)
            ->setVehicle($vehicle)
            ->setDriver($driver)
            ->setType($type)
            ->setDocumentNumber($number)
            ->setValidFrom($validUntil->modify('-1 year'))
            ->setValidUntil($validUntil);
        $this->entityManager->persist($document);

        return $document;
    }

    /** @param list<Vehicle> $vehicles */
    private function addFuelEntries(Company $company, array $vehicles, \DateTimeImmutable $today): void
    {
        foreach ($vehicles as $vehicleIndex => $vehicle) {
            $baseMileage = 90000 + ($vehicleIndex * 50000);
            for ($month = 5; $month >= 0; --$month) {
                $entry = (new VehicleFuelEntry())
                    ->setCompany($company)
                    ->setVehicle($vehicle)
                    ->setEntryDate($today->modify(sprintf('-%d months', $month))->modify('+3 days'))
                    ->setLiters((string) (52 + $vehicleIndex * 18 + (5 - $month) * 2))
                    ->setAmountBam((string) (145 + $vehicleIndex * 70 + (5 - $month) * 8))
                    ->setOdometerKm($baseMileage + (5 - $month) * (850 + $vehicleIndex * 300));
                $this->entityManager->persist($entry);
            }
        }
    }

    /** @param list<Vehicle> $vehicles */
    private function addServices(Company $company, array $vehicles, \DateTimeImmutable $today): void
    {
        $services = [
            [$vehicles[0], 'small', '-5 months', 143200, '185.00', ['engine_oil', 'oil_filter', 'air_filter']],
            [$vehicles[0], 'large', '-1 month', 147600, '620.00', ['engine_oil', 'oil_filter', 'fuel_filter', 'air_filter', 'timing_belt']],
            [$vehicles[1], 'extraordinary', '-3 months', 281900, '1380.00', ['brakes', 'air_dryer_filter']],
            [$vehicles[2], 'small', '-2 months', 94200, '210.00', ['engine_oil', 'oil_filter', 'cabin_filter']],
        ];

        foreach ($services as [$vehicle, $type, $date, $mileage, $cost, $items]) {
            $service = (new VehicleServiceRecord())
                ->setCompany($company)
                ->setVehicle($vehicle)
                ->setType($type)
                ->setServiceDate($today->modify($date))
                ->setOdometerKm($mileage)
                ->setServiceProvider('Auto servis Demo')
                ->setCostBam($cost)
                ->setItems($items)
                ->setNotes('Demonstracijski unos servisa.');
            $this->entityManager->persist($service);
        }
    }

    /** @param list<Vehicle> $vehicles */
    private function addExpenses(Company $company, array $vehicles, \DateTimeImmutable $today): void
    {
        $expenses = [
            [$vehicles[0], VehicleExpenseType::REGISTRATION, '-4 months', '540.00', 'Registracija vozila'],
            [$vehicles[1], VehicleExpenseType::LEASING_INSTALLMENT, '-2 months', '1250.00', 'Mjesecna rata za lizing'],
            [$vehicles[1], VehicleExpenseType::PERIODIC_INSPECTION, '-1 month', '180.00', 'Periodicki tehnicki pregled'],
            [$vehicles[2], VehicleExpenseType::OTHER, '-3 weeks', '95.00', 'Pranje i dezinfekcija'],
        ];

        foreach ($expenses as [$vehicle, $type, $date, $amount, $notes]) {
            $expense = (new VehicleExpense())
                ->setCompany($company)
                ->setVehicle($vehicle)
                ->setType($type)
                ->setExpenseDate($today->modify($date))
                ->setAmountBam($amount)
                ->setNotes($notes);
            $this->entityManager->persist($expense);
        }
    }

    /** @param list<FleetDocument> $documents */
    private function addNotifications(Company $company, User $user, array $documents): void
    {
        foreach (array_slice($documents, 0, 3) as $index => $document) {
            $days = [15, 7, 1][$index];
            $message = sprintf('%s za %s istice za %d %s.', $document->getTypeLabel(), $document->getOwnerLabel(), $days, $days === 1 ? 'dan' : 'dana');
            $eventKey = sprintf('demo_document_%d_%d', $document->getId(), $days);
            $inboxItem = (new UserNotification())
                ->setCompany($company)
                ->setUser($user)
                ->setDocument($document)
                ->setEventKey($eventKey)
                ->setTitle('Upozorenje o isteku evidencije')
                ->setMessageText($message)
                ->setTargetUrl('/documents');
            $this->entityManager->persist($inboxItem);

            foreach ([Notification::CHANNEL_EMAIL, Notification::CHANNEL_WEB_PUSH] as $channel) {
                $notification = (new Notification())
                    ->setCompany($company)
                    ->setDocument($document)
                    ->setInboxItem($inboxItem)
                    ->setChannel($channel)
                    ->setMessageText($message)
                    ->setTriggerDaysBefore($days)
                    ->setRecipient(self::DEMO_EMAIL)
                    ->setEventKey($eventKey)
                    ->markSent();
                $this->entityManager->persist($notification);
            }
        }
    }
}
