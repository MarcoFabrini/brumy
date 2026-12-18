<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use App\Entity\UserValue;
use App\Enum\FuelType;
use App\Enum\OrgRole;
use App\Enum\UserValueKind;
use App\Tests\Factory\OrganizationMemberFactory;
use App\Tests\Factory\RefuelingFactory;
use App\Tests\Factory\UserFactory;
use App\Tests\Factory\VehicleFactory;
use App\Tests\Factory\VehicleShareFactory;
use App\Tests\Support\ApiTestCase;

final class RefuelingControllerTest extends ApiTestCase
{
    public function testListRequiresVehicleId(): void
    {
        [, , $token] = $this->createAuthenticatedUser();
        $this->jsonRequest('GET', '/api/refuelings', session: $token);
        self::assertResponseStatusCodeSame(400);
    }

    public function testCreateRefuelingComputesTotalCost(): void
    {
        [, $org, $token] = $this->createAuthenticatedUser();
        $vehicle = VehicleFactory::createOne(['organization' => $org]);

        $this->jsonRequest('POST', '/api/refuelings', [
            'vehicleId' => $vehicle->getId(),
            'refueledAt' => '2026-05-01',
            'km' => 50000,
            'liters' => '40.000',
            'pricePerLiter' => '1.8000',
            'fuelType' => 'diesel',
            'fullTank' => true,
        ], session: $token);

        self::assertResponseStatusCodeSame(201);
        // total_cost è una GENERATED column del DB: 40 × 1.8 = 72.00
        self::assertSame('72.00', $this->jsonBody()['totalCost']);
    }

    /**
     * @param array<string, mixed> $overrides
     */
    #[DataProvider('invalidAmounts')]
    public function testCreateRefuelingRejectsInvalidAmounts(array $overrides): void
    {
        [, $org, $token] = $this->createAuthenticatedUser();
        $vehicle = VehicleFactory::createOne(['organization' => $org]);

        $this->jsonRequest('POST', '/api/refuelings', [
            'vehicleId' => $vehicle->getId(),
            'refueledAt' => '2026-05-01',
            'km' => 50000,
            'liters' => '40.000',
            'pricePerLiter' => '1.8000',
            ...$overrides,
        ], session: $token);

        self::assertResponseStatusCodeSame(422);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidAmounts(): iterable
    {
        yield 'zero liters' => [['liters' => '0']];
        yield 'empty liters' => [['liters' => '']];
        yield 'liters over the column' => [['liters' => '999999.000']];
        yield 'zero price' => [['pricePerLiter' => '0']];
        yield 'price over the column' => [['pricePerLiter' => '999.0000']];
        yield 'absurd km' => [['km' => 2_000_000_000]];
    }

    public function testListByVehiclePaginated(): void
    {
        [, $org, $token] = $this->createAuthenticatedUser();
        $vehicle = VehicleFactory::createOne(['organization' => $org]);
        RefuelingFactory::createMany(15, ['organization' => $org, 'vehicle' => $vehicle]);

        $this->jsonRequest('GET', '/api/refuelings?vehicleId='.$vehicle->getId().'&limit=5', session: $token);
        self::assertResponseIsSuccessful();
        self::assertCount(5, $this->jsonBody());
    }

    public function testUpdateRefuelingRecomputesTotalCost(): void
    {
        [, $org, $token] = $this->createAuthenticatedUser();
        $vehicle = VehicleFactory::createOne(['organization' => $org]);
        $r = RefuelingFactory::createOne([
            'organization' => $org, 'vehicle' => $vehicle,
            'liters' => '30.000', 'pricePerLiter' => '1.5000',
        ]);

        $this->jsonRequest('PUT', '/api/refuelings/'.$r->getId(), [
            'vehicleId' => $vehicle->getId(),
            'refueledAt' => '2026-05-01', 'km' => 60000,
            'liters' => '50.000', 'pricePerLiter' => '2.0000',
            'fuelType' => 'diesel', 'fullTank' => true,
        ], session: $token);

        self::assertResponseIsSuccessful();
        self::assertSame('100.00', $this->jsonBody()['totalCost']);
    }

    public function testDeleteRefueling(): void
    {
        [, $org, $token] = $this->createAuthenticatedUser();
        $vehicle = VehicleFactory::createOne(['organization' => $org]);
        $r = RefuelingFactory::createOne(['organization' => $org, 'vehicle' => $vehicle]);
        $id = $r->getId();

        $this->jsonRequest('DELETE', '/api/refuelings/'.$id, session: $token);
        self::assertResponseStatusCodeSame(204);
    }

    public function testCannotCreateRefuelingOnCrossTenantVehicle(): void
    {
        [, , $tokenA] = $this->createAuthenticatedUser();
        [, $orgB] = $this->createAuthenticatedUser();
        $vehicleB = VehicleFactory::createOne(['organization' => $orgB]);

        $this->jsonRequest('POST', '/api/refuelings', [
            'vehicleId' => $vehicleB->getId(),
            'refueledAt' => '2026-05-01', 'km' => 100,
            'liters' => '20.000', 'pricePerLiter' => '1.5000',
            'fuelType' => 'gasoline', 'fullTank' => true,
        ], session: $tokenA);

        self::assertResponseStatusCodeSame(404);
    }

    public function testCreateStoresStationAsOwnerValue(): void
    {
        // L'admin dell'org salva sul veicolo di un membro: la voce va nella lista del proprietario
        [, $org, $token] = $this->createAuthenticatedUser(OrgRole::OWNER);
        $owner = UserFactory::createOne();
        OrganizationMemberFactory::createOne(['user' => $owner, 'organization' => $org, 'role' => OrgRole::MEMBER]);
        $vehicle = VehicleFactory::createOne(['organization' => $org]);
        VehicleShareFactory::new()->asAdmin()->create(['vehicle' => $vehicle, 'user' => $owner]);

        $this->jsonRequest('POST', '/api/refuelings', $this->refuelingBody($vehicle->getId(), ' Q8  Via Roma '), session: $token);
        self::assertResponseStatusCodeSame(201);
        $station = $this->jsonBody()['station'];
        self::assertSame('Q8 Via Roma', $station['name']);

        $this->jsonRequest('POST', '/api/refuelings', $this->refuelingBody($vehicle->getId(), 'q8 via roma'), session: $token);
        self::assertResponseStatusCodeSame(201);
        self::assertSame($station['id'], $this->jsonBody()['station']['id']);

        $value = static::getContainer()->get('doctrine')->getRepository(UserValue::class)->find($station['id']);
        self::assertNotNull($value);
        self::assertSame($owner->getId(), $value->getUser()->getId());
        self::assertSame(UserValueKind::STATION, $value->getKind());
    }

    public function testBlankStationIsNull(): void
    {
        [, $org, $token] = $this->createAuthenticatedUser();
        $vehicle = VehicleFactory::createOne(['organization' => $org]);

        $this->jsonRequest('POST', '/api/refuelings', $this->refuelingBody($vehicle->getId(), '  '), session: $token);

        self::assertResponseStatusCodeSame(201);
        self::assertNull($this->jsonBody()['station']);
        self::assertSame([], static::getContainer()->get('doctrine')->getRepository(UserValue::class)->findAll());
    }

    public function testConsumptionOfTheFillIsReturnedOnCreateAndDetail(): void
    {
        [, $org, $token] = $this->createAuthenticatedUser();
        $vehicle = VehicleFactory::createOne(['organization' => $org]);
        // Un altro veicolo con pieni propri non deve entrare nel calcolo.
        RefuelingFactory::createOne(['organization' => $org, 'vehicle' => VehicleFactory::createOne(['organization' => $org]), 'refueledAt' => new \DateTimeImmutable('2026-05-05'), 'km' => 10400]);

        $first = $this->createFill((int) $vehicle->getId(), $token, '2026-05-01', 10000, '40.000');
        self::assertArrayHasKey('consumption', $first);
        self::assertNull($first['consumption'], 'il primo pieno è solo il punto di partenza');

        $partial = $this->createFill((int) $vehicle->getId(), $token, '2026-05-08', 10300, '10.000', full: false);
        self::assertNull($partial['consumption']);

        // (10650 - 10000) / (10 + 30) = 16.25 km/l
        $second = $this->createFill((int) $vehicle->getId(), $token, '2026-05-15', 10650, '30.000');
        self::assertSame(16.25, $second['consumption']);

        $this->jsonRequest('GET', '/api/refuelings/'.$second['id'], session: $token);
        self::assertSame(16.25, $this->jsonBody()['consumption']);
    }

    public function testEditingAnEarlierRefuelingChangesTheConsumptionOfTheNextFill(): void
    {
        [, $org, $token] = $this->createAuthenticatedUser();
        $vehicle = VehicleFactory::createOne(['organization' => $org]);
        $first = $this->createFill((int) $vehicle->getId(), $token, '2026-05-01', 10000, '40.000');
        $second = $this->createFill((int) $vehicle->getId(), $token, '2026-05-15', 10500, '40.000');
        self::assertSame(12.5, $second['consumption']);

        $this->jsonRequest('PUT', '/api/refuelings/'.$first['id'], [...$this->refuelingBody($vehicle->getId(), null), 'km' => 10100], session: $token);
        self::assertResponseIsSuccessful();
        self::assertNull($this->jsonBody()['consumption']);

        $this->jsonRequest('GET', '/api/refuelings/'.$second['id'], session: $token);
        self::assertSame(10, $this->jsonBody()['consumption']);
    }

    /** @return array<string, mixed> */
    private function createFill(int $vehicleId, string $token, string $date, int $km, string $liters, bool $full = true): array
    {
        $this->jsonRequest('POST', '/api/refuelings', [
            ...$this->refuelingBody($vehicleId, null),
            'refueledAt' => $date, 'km' => $km, 'liters' => $liters, 'fullTank' => $full,
        ], session: $token);
        self::assertResponseStatusCodeSame(201);

        return $this->jsonBody();
    }

    /**
     * @return array<string, mixed>
     */
    private function refuelingBody(?int $vehicleId, ?string $station): array
    {
        return [
            'vehicleId' => $vehicleId,
            'refueledAt' => '2026-05-01', 'km' => 100,
            'liters' => '20.000', 'pricePerLiter' => '1.5000',
            'fuelType' => 'diesel', 'fullTank' => true,
            'station' => $station,
        ];
    }
}
