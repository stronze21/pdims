<?php

// Pure predicate doubles. No Laravel bootstrap, PDO, configuration or database.
require dirname(__DIR__, 2) . '/app/Services/Pharmacy/PendingOrderScope.php';

final class PendingPredicate
{
    private array $terms = [];
    private function add($boolean, $column, $operator = null, $value = null): self
    {
        if (is_callable($column)) {
            $nested = new self;
            $column($nested);
            $predicate = fn ($row) => $nested->matches($row);
        } else {
            if ($value === null) { $value = $operator; $operator = '='; }
            $field = substr($column, 4);
            $predicate = static function ($row) use ($field, $operator, $value) {
                if ($row[$field] === null) return false;
                return match ($operator) {
                    '=' => $row[$field] == $value,
                    '>=' => $row[$field] >= $value,
                    '<' => $row[$field] < $value,
                    default => throw new RuntimeException('Unexpected operator'),
                };
            };
        }
        $this->terms[] = [$boolean, $predicate];
        return $this;
    }
    public function where($column, $operator = null, $value = null): self { return $this->add('and', $column, $operator, $value); }
    public function orWhere($column, $operator = null, $value = null): self { return $this->add('or', $column, $operator, $value); }
    public function whereIn($column, $values): self {
        $field = substr($column, 4);
        $this->terms[] = ['and', fn ($row) => in_array($row[$field], $values, true)];
        return $this;
    }
    public function whereNull($column): self {
        $field = substr($column, 4);
        $this->terms[] = ['and', fn ($row) => $row[$field] === null];
        return $this;
    }
    public function matches($row): bool {
        $any = false; $group = true;
        foreach ($this->terms as [$boolean, $predicate]) {
            if ($boolean === 'or') { $any = $any || $group; $group = true; }
            $group = $group && $predicate($row);
        }
        return $any || $group;
    }
}
$checks = 0;
foreach ([null, 'A', 'B'] as $location) {
    $query = \App\Services\Pharmacy\PendingOrderScope::apply(new PendingPredicate, '2026-12-13', '2026-12-15', $location);
    foreach (['2026-12-12', '2026-12-13', '2026-12-14 23:59:59.999', '2026-12-15'] as $date) {
        foreach (['U', 'P', 'S', 'X'] as $status) {
            foreach ([null, '', 'SLIP'] as $slip) {
                foreach (['A', 'B'] as $rowLocation) {
                    $row = ['dodate' => $date, 'estatus' => $status, 'pcchrgcod' => $slip, 'loc_code' => $rowLocation];
                    $expected = $date >= '2026-12-13' && $date < '2026-12-15'
                        && (in_array($status, ['U', 'P'], true) || ($status === 'S' && ($slip === null || $slip === '')))
                        && ($location === null || $location === $rowLocation);
                    if ($query->matches($row) !== $expected) throw new RuntimeException('Pending status/date/location predicate changed');
                    $checks++;
                }
            }
        }
    }
}
echo "PASS: $checks pending-order status, charge-slip, location and date-boundary combinations (PHP doubles only).\n";
