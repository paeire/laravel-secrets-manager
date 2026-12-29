<?php

namespace Paeire\LaravelSecretsManager;

use Illuminate\Cache\FileStore;

class SecretsFileStore extends FileStore
{
    protected function getPayload($key)
    {
        try {
            $contents = (string) $this->files->get($this->path($key), true);
        } catch (\Exception $e) {
            return $this->emptyPayload();
        }

        $remaining = (int) substr($contents, 0, 10) - $this->currentTime();

        if ($remaining <= 0 || preg_match('~\As:\d+:"([A-Za-z0-9+/=]++)";\z~', substr($contents, 10), $match) !== 1) {
            $this->forget($key);

            return $this->emptyPayload();
        }

        return ['data' => $match[1], 'time' => $remaining];
    }
}
