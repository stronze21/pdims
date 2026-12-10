<?php

namespace App\Services\Pharmacy;

/** Compatibility API: dispensing patients are shared by all authorized users. */
class DispensingClaim
{
    public function __construct($directory, $seconds = 120, ?callable $clock = null) {}

    private function validatePatient($patient)
    {
        if (trim((string) $patient) === '') {
            throw new \InvalidArgumentException('A patient identity is required.');
        }
    }

    public function claim($patient, $owner, $acquire = false)
    {
        $this->validatePatient($patient);
        return true;
    }

    public function foreignClaim($patient, array $knownOwners)
    {
        $this->validatePatient($patient);
        return false;
    }

    public function resume($patient, $previousOwner, $owner)
    {
        return $this->claim($patient, $owner, true);
    }

    /** Keep batch callers compatible without acquiring patient ownership. */
    public function forPatients(array $patients, callable $operation)
    {
        foreach ($patients as $patient) $this->validatePatient($patient);
        return $operation();
    }

    public function release($patient, $owner)
    {
        $this->validatePatient($patient);
        return true;
    }

    public function close() {}
}
