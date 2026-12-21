<?php

declare(strict_types=1);

namespace App\Insightly\Resources;

use App\Domain\Organizations\Organization;

interface OrganizationResource
{
    public function create(Organization $organization): int;

    public function get(int $id): array;

    public function update(Organization $organization, int $id): void;

    public function delete(int $id): void;

    public function findIdByEmail(string $email): ?int;

    public function findIdByVat(string $vat): ?int;
}
