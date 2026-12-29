<?php

namespace Templite\Cms\Services\Ai\Connections;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Templite\Cms\Models\Manager;

final class SharedConnections
{
    public function ready(): bool
    {
        try {
            $this->cipher();

            return true;
        } catch (ConnectionError) {
            return false;
        }
    }

    public function store(string $id, string $name, #[\SensitiveParameter] string $token, Manager $manager): void
    {
        $ciphertext = $this->encrypt($id, $token);
        DB::transaction(function () use ($id, $name, $ciphertext, $manager): void {
            DB::table('cms_ai_connections')->insert([
                'connection_id' => $id,
                'name' => $name,
                'ciphertext' => $ciphertext,
                'key_version' => config('templite-ai.key_version'),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->grant($id, $manager);
        });
    }

    public function grant(string $id, Manager $manager): void
    {
        if (! $manager->is_active || ! $manager->hasPermission('ai.use')) {
            throw new ConnectionError('ACCESS_DENIED');
        }
        DB::table('cms_ai_connection_access')->insertOrIgnore(['connection_id' => $id, 'manager_id' => $manager->id]);
    }

    public function allowed(string $id, Manager $manager): bool
    {
        return $manager->is_active && $manager->hasPermission('ai.use')
            && DB::table('cms_ai_connection_access as a')
                ->join('cms_ai_connections as c', 'c.connection_id', '=', 'a.connection_id')
                ->where('a.manager_id', $manager->id)->where('a.connection_id', $id)
                ->where('c.activated', true)->exists();
    }

    public function token(string $id, Manager $manager, bool $manage = false): string
    {
        $allowed = $manage ? $manager->hasPermission('ai.connections.manage') : $this->allowed($id, $manager);
        if (! $allowed || ! $manager->is_active || ! $manager->hasPermission('ai.use')) {
            throw new ConnectionError('ACCESS_DENIED');
        }
        $row = DB::table('cms_ai_connections')->where('connection_id', $id)->first();
        if (! $row || $row->connection_id !== $id) {
            throw new ConnectionError('ACCESS_DENIED');
        }

        return $this->decrypt($row);
    }

    public function rotate(): int
    {
        $version = config('templite-ai.key_version');
        $this->cipher();
        if ($version < 2 || config('templite-ai.previous_key') === config('templite-ai.master_key')) {
            throw new ConnectionError('MASTER_KEY');
        }

        return DB::transaction(function () use ($version): int {
            $count = 0;
            foreach (DB::table('cms_ai_connections')->lockForUpdate()->get() as $row) {
                $token = $this->decrypt($row, true);
                if ((int) $row->key_version === $version) {
                    continue;
                }
                DB::table('cms_ai_connections')->where('connection_id', $row->connection_id)->update([
                    'ciphertext' => $this->encrypt($row->connection_id, $token),
                    'key_version' => $version,
                    'updated_at' => now(),
                ]);
                $count++;
            }

            return $count;
        });
    }

    private function cipher(bool $previous = false): Encrypter
    {
        $value = (string) config('templite-ai.'.($previous ? 'previous_key' : 'master_key'));
        $key = str_starts_with($value, 'base64:') ? base64_decode(substr($value, 7), true) : false;
        if ($key === false || strlen($key) !== 32 || hash_equals(app('encrypter')->getKey(), $key)
            || config('templite-ai.key_version') < 1) {
            throw new ConnectionError('MASTER_KEY');
        }

        return new Encrypter($key, 'AES-256-CBC');
    }

    private function encrypt(string $id, #[\SensitiveParameter] string $token): string
    {
        if (! AccountApi::validToken($token)) {
            throw new ConnectionError('INVALID_TOKEN');
        }

        return $this->cipher()->encryptString(AccountApi::installation().'|'.$id.'|'.$token);
    }

    private function decrypt(object $row, bool $rotating = false): string
    {
        $offset = config('templite-ai.key_version') - (int) $row->key_version;
        if ($offset !== 0 && ! ($rotating && $offset === 1)) {
            throw new ConnectionError('MASTER_KEY');
        }
        try {
            $payload = $this->cipher($offset === 1)->decryptString($row->ciphertext);
        } catch (DecryptException) {
            throw new ConnectionError('MASTER_KEY');
        }
        $prefix = AccountApi::installation().'|'.$row->connection_id.'|';
        $token = substr($payload, strlen($prefix));
        if (! str_starts_with($payload, $prefix) || ! AccountApi::validToken($token)) {
            throw new ConnectionError('MASTER_KEY');
        }

        return $token;
    }
}
