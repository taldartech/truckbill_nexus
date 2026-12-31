<?php

namespace App\Support\Database;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Portable case-insensitive LIKE for PostgreSQL and MySQL 8.4.
 */
final class CaseInsensitiveLike
{
    /** @var list<string> */
    private const MYSQL_COLUMNS = [
        'account_holder_name',
        'address',
        'bank_name',
        'challan_number',
        'chassis_number',
        'city',
        'code',
        'company_name',
        'contact_name',
        'contact_number',
        'contact_person',
        'delivery_location',
        'dr_number',
        'email',
        'enquiry_number',
        'external_business_name',
        'external_customer_name',
        'external_reference',
        'from_text',
        'gstin',
        'haste',
        'hire_number',
        'invoice_number',
        'lr_number',
        'main_challan_number',
        'manual_invoice_number',
        'mobile',
        'voucher_number',
        'make',
        'model',
        'name',
        'paid_to',
        'pan',
        'party_name',
        'pickup_location',
        'registration_number',
        'short_name',
        'state',
        'to_text',
    ];

    public static function escape(string $term): string
    {
        return str_replace(
            ['\\', '%', '_'],
            ['\\\\', '\\%', '\\_'],
            $term,
        );
    }

    public static function containsPattern(string $term): string
    {
        $escaped = self::escape(trim($term));
        $driver = DB::connection()->getDriverName();

        if ($driver === 'pgsql') {
            return '%'.mb_strtolower($escaped, 'UTF-8').'%';
        }

        return '%'.mb_strtolower($escaped, 'UTF-8').'%';
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $builder
     * @param  list<string>  $columns
     * @return Builder<TModel>
     */
    public static function whereAnyContains(Builder $builder, array $columns, string $term): Builder
    {
        if ($columns === []) {
            throw new InvalidArgumentException('At least one column is required for search.');
        }

        $pattern = self::containsPattern($term);
        $driver = DB::connection()->getDriverName();

        return $builder->where(function (Builder $inner) use ($columns, $pattern, $driver): void {
            foreach ($columns as $index => $column) {
                self::assertSupportedColumn($column);
                if ($driver === 'pgsql') {
                    if ($index === 0) {
                        $inner->where($column, 'ilike', $pattern);
                    } else {
                        $inner->orWhere($column, 'ilike', $pattern);
                    }

                    continue;
                }

                // Column is allow-listed; emit a literal SQL fragment for Larastan.
                $sql = match ($column) {
                    'account_holder_name' => 'LOWER(`account_holder_name`) LIKE ?',
                    'address' => 'LOWER(`address`) LIKE ?',
                    'bank_name' => 'LOWER(`bank_name`) LIKE ?',
                    'challan_number' => 'LOWER(`challan_number`) LIKE ?',
                    'chassis_number' => 'LOWER(`chassis_number`) LIKE ?',
                    'city' => 'LOWER(`city`) LIKE ?',
                    'code' => 'LOWER(`code`) LIKE ?',
                    'company_name' => 'LOWER(`company_name`) LIKE ?',
                    'contact_name' => 'LOWER(`contact_name`) LIKE ?',
                    'contact_number' => 'LOWER(`contact_number`) LIKE ?',
                    'contact_person' => 'LOWER(`contact_person`) LIKE ?',
                    'delivery_location' => 'LOWER(`delivery_location`) LIKE ?',
                    'dr_number' => 'LOWER(`dr_number`) LIKE ?',
                    'email' => 'LOWER(`email`) LIKE ?',
                    'enquiry_number' => 'LOWER(`enquiry_number`) LIKE ?',
                    'external_business_name' => 'LOWER(`external_business_name`) LIKE ?',
                    'external_customer_name' => 'LOWER(`external_customer_name`) LIKE ?',
                    'external_reference' => 'LOWER(`external_reference`) LIKE ?',
                    'from_text' => 'LOWER(`from_text`) LIKE ?',
                    'gstin' => 'LOWER(`gstin`) LIKE ?',
                    'haste' => 'LOWER(`haste`) LIKE ?',
                    'hire_number' => 'LOWER(`hire_number`) LIKE ?',
                    'invoice_number' => 'LOWER(`invoice_number`) LIKE ?',
                    'lr_number' => 'LOWER(`lr_number`) LIKE ?',
                    'main_challan_number' => 'LOWER(`main_challan_number`) LIKE ?',
                    'manual_invoice_number' => 'LOWER(`manual_invoice_number`) LIKE ?',
                    'mobile' => 'LOWER(`mobile`) LIKE ?',
                    'make' => 'LOWER(`make`) LIKE ?',
                    'model' => 'LOWER(`model`) LIKE ?',
                    'name' => 'LOWER(`name`) LIKE ?',
                    'paid_to' => 'LOWER(`paid_to`) LIKE ?',
                    'pan' => 'LOWER(`pan`) LIKE ?',
                    'party_name' => 'LOWER(`party_name`) LIKE ?',
                    'pickup_location' => 'LOWER(`pickup_location`) LIKE ?',
                    'registration_number' => 'LOWER(`registration_number`) LIKE ?',
                    'short_name' => 'LOWER(`short_name`) LIKE ?',
                    'state' => 'LOWER(`state`) LIKE ?',
                    'to_text' => 'LOWER(`to_text`) LIKE ?',
                    'voucher_number' => 'LOWER(`voucher_number`) LIKE ?',
                    default => throw new InvalidArgumentException("Unsupported LIKE column [{$column}]."),
                };
                if ($index === 0) {
                    $inner->whereRaw($sql, [$pattern]);
                } else {
                    $inner->orWhereRaw($sql, [$pattern]);
                }
            }
        });
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $builder
     * @return Builder<TModel>
     */
    public static function whereContains(Builder $builder, string $column, string $term): Builder
    {
        return self::whereAnyContains($builder, [$column], $term);
    }

    private static function assertSupportedColumn(string $column): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            return;
        }

        if (! in_array($column, self::MYSQL_COLUMNS, true)) {
            throw new InvalidArgumentException("Unsupported LIKE column [{$column}].");
        }
    }
}
