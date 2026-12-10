<?php

namespace App\Services\Pharmacy;

/** Shared-host ownership leases. No database connection or SQL application lock. */
class DispensingClaim
{
    private $directory;
    private $seconds;
    private $clock;
    private $handles = [];
    private $owners = [];

    public function __construct($directory, $seconds = 120, ?callable $clock = null)
    {
        $this->directory = $directory;
        $this->seconds = max(60, (int) $seconds);
        $this->clock = $clock ?: function () { return time(); };
    }

    private function key($patient)
    {
        $patient = strtoupper(trim((string) $patient));
        if ($patient === '') throw new \InvalidArgumentException('A patient identity is required.');
        return hash('sha256', $patient);
    }

    private function handle($key)
    {
        if (isset($this->handles[$key])) return $this->handles[$key];
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0770, true) && !is_dir($this->directory)) {
            throw new \RuntimeException('Shared dispensing claim storage is unavailable.');
        }
        $handle = @fopen($this->directory . DIRECTORY_SEPARATOR . $key . '.json', 'c+');
        if (!$handle) throw new \RuntimeException('Shared dispensing claim storage is unavailable.');
        // Never wait for another request. Holding this guard through the write
        // prevents lease expiry from admitting a second writer mid-operation.
        if (!flock($handle, LOCK_EX | LOCK_NB)) { fclose($handle); return null; }
        return $this->handles[$key] = $handle;
    }

    private function read($handle)
    {
        rewind($handle);
        $contents = stream_get_contents($handle);
        if ($contents === '') return [];
        $record = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($record) || !isset($record['owner'], $record['expires'])) {
            throw new \RuntimeException('Shared dispensing claim storage needs review.');
        }
        return $record;
    }

    private function write($handle, array $record)
    {
        $json = json_encode($record, JSON_THROW_ON_ERROR);
        rewind($handle);
        if (!ftruncate($handle, 0) || fwrite($handle, $json) !== strlen($json) || !fflush($handle)) {
            throw new \RuntimeException('Unable to persist dispensing ownership.');
        }
    }

    /** Acquire only on explicit entry/retry; ordinary writes may only renew ownership. */
    public function claim($patient, $owner, $acquire = false)
    {
        $key = $this->key($patient);
        $handle = $this->handle($key);
        if (!$handle) return false;
        $record = $this->read($handle);
        $now = ($this->clock)();
        $matches = isset($record['owner']) && hash_equals($record['owner'], hash('sha256', $owner));
        $held = isset($this->owners[$key]) && hash_equals($this->owners[$key], $owner);
        $active = $held || ($record['expires'] ?? 0) > $now;
        if (($active && !$matches) || (!$active && !$acquire)) {
            $this->closeKey($key);
            return false;
        }
        $this->write($handle, ['owner' => hash('sha256', $owner), 'expires' => $now + $this->seconds]);
        $this->owners[$key] = $owner;
        return true;
    }

    /** One-time reload handoff: the previous page loses ownership atomically. */
    public function foreignClaim($patient, array $knownOwners)
    {
        $key = $this->key($patient);
        $alreadyHeld = isset($this->handles[$key]);
        $handle = $this->handle($key);
        if (!$handle) return false; // Busy is unresolved, not proof of another user.
        try {
            $record = $this->read($handle);
            if (($record['expires'] ?? 0) <= ($this->clock)()) return false;
            foreach ($knownOwners as $owner) {
                if (hash_equals($record['owner'], hash('sha256', $owner))) return false;
            }
            return true;
        } finally { if (!$alreadyHeld) $this->closeKey($key); }
    }

    /** One-time reload handoff: the previous page loses ownership atomically. */
    public function resume($patient, $previousOwner, $owner)
    {
        $key = $this->key($patient);
        $handle = $this->handle($key);
        if (!$handle) return false;
        $record = $this->read($handle);
        if (!isset($record['owner']) || !hash_equals($record['owner'], hash('sha256', $previousOwner))) {
            $this->closeKey($key);
            return false;
        }
        $this->write($handle, ['owner' => hash('sha256', $owner), 'expires' => ($this->clock)() + $this->seconds]);
        $this->owners[$key] = $owner;
        return true;
    }

    /** Batch services use short claims; a screen's existing claim stays owned by its tab. */
    public function forPatients(array $patients, callable $operation)
    {
        $patients = array_values(array_unique(array_map(function ($patient) { return strtoupper(trim((string) $patient)); }, $patients)));
        sort($patients, SORT_STRING);
        $temporary = [];
        try {
            foreach ($patients as $patient) {
                $key = $this->key($patient);
                $existing = $this->owners[$key] ?? null;
                $owner = $existing ?: bin2hex(random_bytes(32));
                if (!$this->claim($patient, $owner, $existing === null)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'dispensing' => 'A selected patient is already being dispensed in another tab or by another user. No processing was started.',
                    ]);
                }
                if ($existing === null) $temporary[$patient] = $owner;
            }
            return $operation();
        } finally {
            foreach ($temporary as $patient => $owner) $this->release($patient, $owner);
        }
    }

    public function release($patient, $owner)
    {
        $key = $this->key($patient);
        $handle = $this->handle($key);
        if (!$handle) return false;
        try {
            $record = $this->read($handle);
            if (!isset($record['owner']) || !hash_equals($record['owner'], hash('sha256', $owner))) return false;
            $this->write($handle, ['owner' => '', 'expires' => 0]);
            unset($this->owners[$key]);
            return true;
        } finally { $this->closeKey($key); }
    }

    private function closeKey($key)
    {
        if (isset($this->handles[$key])) {
            flock($this->handles[$key], LOCK_UN);
            fclose($this->handles[$key]);
            unset($this->handles[$key]);
        }
    }

    public function close()
    {
        foreach (array_keys($this->handles) as $key) $this->closeKey($key);
        $this->owners = [];
    }

    public function __destruct() { $this->close(); }
}
