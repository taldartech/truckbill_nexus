<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Registry;

use App\Domains\Ulip\Contracts\UlipApiAdapter;
use App\Models\Ulip\UlipApi;
use Illuminate\Contracts\Container\Container;

final class UlipApiRegistry
{
    /** @var array<string, UlipApiAdapter> */
    private array $adaptersByCode = [];

    public function __construct(
        private readonly Container $container,
    ) {}

    /**
     * @param  list<class-string<UlipApiAdapter>>  $adapterClasses
     */
    public function registerAdapters(array $adapterClasses): void
    {
        foreach ($adapterClasses as $class) {
            $adapter = $this->container->make($class);
            $this->adaptersByCode[$adapter->code()] = $adapter;
        }
    }

    public function findApi(string $code): ?UlipApi
    {
        return UlipApi::query()->where('code', $code)->first();
    }

    public function adapterFor(string $code): ?UlipApiAdapter
    {
        return $this->adaptersByCode[$code] ?? null;
    }

    /**
     * @return array{api: UlipApi, adapter: UlipApiAdapter}|null
     */
    public function resolve(string $code): ?array
    {
        $api = $this->findApi($code);
        if ($api === null) {
            return null;
        }

        $adapter = $this->adapterFor($code);
        if ($adapter === null) {
            return null;
        }

        return [
            'api' => $api,
            'adapter' => $adapter,
        ];
    }
}
