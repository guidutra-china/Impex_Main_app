<?php

namespace App\Domain\Financial\Support;

use Carbon\CarbonImmutable;

/**
 * Vencimento calculado para uma parcela. "Estimado" quando depende de prazo
 * médio em vez de uma data real do documento ou do embarque.
 */
final readonly class DueDate
{
    public function __construct(
        public CarbonImmutable $date,
        public bool $estimated = false,
    ) {}

    public function addDays(int $days): self
    {
        return new self($this->date->addDays($days), $this->estimated);
    }
}
