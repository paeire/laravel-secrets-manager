<?php

namespace Paeire\LaravelSecretsManager\Tests\Fakes;

class UnserializeProbe
{
    public static bool $used = false;

    public function __wakeup(): void
    {
        self::$used = true;
    }
}
