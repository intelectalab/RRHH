<?php

namespace App\Modules\WhiteLabel\Application;

use App\Shared\Audit\AuditLogger;
use App\Shared\Branding\BrandingResolver as Resolver;
use App\Shared\Exceptions\AyniException;
use App\Shared\Features\PlanFeatures;
use App\Shared\Files\FileService;
use App\Shared\Files\Models\StoredFile;
use App\Shared\Outbox\Contracts\OutboxWriter;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * WLB-1 · WLB-4 · Marca de la organización (o de una empresa, RN-WLB-05): nombre, logotipos, favicon, colores, mensaje
 * de inicio y pie de correo. Guardar la publica al instante, sin desplegar nada.
 *
 * - RN-WLB-01: logo y nombre siempre; colores, remitente propio y ocultar la marca del producto según el plan. Lo que
 *   el plan no trae se rechaza en el servidor (403 plan_feature_required) y, si ya estaba guardado, se conserva sin
 *   aplicarse.
 * - RN-WLB-02: el color principal debe alcanzar el contraste mínimo (parámetro marca.contraste_minimo) con el texto
 *   blanco del armazón; si no, se rechaza explicando el contraste obtenido y un color ajustado que sí cumple. La
 *   variante oscura se calcula para el fondo oscuro.
 */
final class Branding
{
    private const LIGHT_TEXT = '#FFFFFF';

    private const DARK_SURFACE = '#111827';

    public const ASSET_KINDS = ['logo' => 'logo_file_id', 'logo_dark' => 'logo_dark_file_id', 'favicon' => 'favicon_file_id'];

    private const IMAGE_MIMES = ['image/png', 'image/jpeg', 'image/webp', 'image/x-icon', 'image/vnd.microsoft.icon'];

    public function __construct(
        private readonly Resolver $resolver,
        private readonly PlanFeatures $features,
        private readonly ParameterResolver $parameters,
        private readonly FileService $files,
        private readonly AuditLogger $audit,
        private readonly OutboxWriter $outbox,
    ) {}

    /** @return array<string, mixed> */
    public function show(?string $legalEntityId): array
    {
        $this->entity($legalEntityId);
        $row = $this->resolver->row($legalEntityId);
        $min = $this->minContrast($legalEntityId);
        $primary = $row?->primary_color;

        return [
            'legal_entity_id' => $legalEntityId,
            'product_name' => $row?->product_name, 'primary_color' => $primary, 'accent_color' => $row?->accent_color,
            'login_message' => $row?->login_message, 'email_footer' => $row?->email_footer, 'email_sender_name' => $row?->email_sender_name,
            'hide_product_brand' => $row !== null && (bool) $row->hide_product_brand,
            'has_logo' => $row?->logo_file_id !== null, 'has_logo_dark' => $row?->logo_dark_file_id !== null, 'has_favicon' => $row?->favicon_file_id !== null,
            'published_at' => $row?->published_at === null ? null : CarbonImmutable::parse((string) $row->published_at)->toIso8601String(),
            'features' => $this->resolver->features(),
            'contrast' => ['minimum' => $min, 'ratio' => $primary === null ? null : round(self::contrast((string) $primary, self::LIGHT_TEXT), 2),
                'ok' => $primary === null || self::contrast((string) $primary, self::LIGHT_TEXT) >= $min],
            'effective' => $this->resolver->effective($legalEntityId),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(?string $legalEntityId, array $input): array
    {
        $this->entity($legalEntityId);
        $row = $this->resolver->row($legalEntityId);
        $values = [];
        foreach (['product_name' => 120, 'login_message' => 500, 'email_footer' => 1000, 'email_sender_name' => 120] as $k => $max) {
            if (array_key_exists($k, $input)) {
                $values[$k] = $this->text($input[$k], $k, $max);
            }
        }
        foreach (['primary_color', 'accent_color'] as $k) {
            if (array_key_exists($k, $input)) {
                $color = $this->color($input[$k], $k);
                if ($color !== ($row?->{$k}) && $color !== null) {
                    $this->requireFeature(Resolver::FEATURE_COLORS);
                }
                $values[$k] = $color;
            }
        }
        if (array_key_exists('hide_product_brand', $input)) {
            $hide = filter_var($input['hide_product_brand'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($hide === null) {
                throw self::invalid('hide_product_brand', (string) trans('white_label.errors.invalid', ['field' => 'hide_product_brand']));
            }
            if ($hide && ! ($row !== null && (bool) $row->hide_product_brand)) {
                $this->requireFeature(Resolver::FEATURE_REMOVE_BRAND);
            }
            $values['hide_product_brand'] = $hide;
        }
        $primary = array_key_exists('primary_color', $values) ? $values['primary_color'] : $row?->primary_color;
        if (array_key_exists('primary_color', $values) && $primary !== null) {
            $min = $this->minContrast($legalEntityId);
            $ratio = self::contrast((string) $primary, self::LIGHT_TEXT);
            if ($ratio < $min) {
                $suggested = self::adjust((string) $primary, self::LIGHT_TEXT, $min, -1);
                throw new AyniException('insufficient_contrast', 422, (string) trans('white_label.errors.contrast', ['ratio' => round($ratio, 2), 'minimum' => $min, 'suggested' => $suggested]),
                    [['field' => 'primary_color', 'rule' => 'contrast', 'message' => (string) trans('white_label.errors.contrast', ['ratio' => round($ratio, 2), 'minimum' => $min, 'suggested' => $suggested])]],
                    ['ratio' => round($ratio, 2), 'minimum' => $min, 'suggested_color' => $suggested]);
            }
        }
        if (array_key_exists('primary_color', $values) || array_key_exists('accent_color', $values)) {
            $values['theme_tokens'] = $primary === null ? null : json_encode($this->tokens((string) $primary, $values['accent_color'] ?? $row?->accent_color, $legalEntityId), JSON_THROW_ON_ERROR);
        }
        $values['published_at'] = now();
        $id = DB::transaction(function () use ($row, $values, $legalEntityId): string {
            if ($row === null) {
                $id = (string) DB::table('tenant_brandings')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'legal_entity_id' => $legalEntityId] + $values);
            } else {
                $id = (string) $row->id;
                DB::table('tenant_brandings')->where('id', $id)->update($values);
            }
            $this->audit->record('branding.updated', 'TenantBranding', $id, $row === null ? null : array_intersect_key((array) $row, $values), $values);
            $this->outbox->record(DomainEventTypes::BRANDING_UPDATED, 'tenant_branding', $id, ['branding_id' => $id, 'legal_entity_id' => $legalEntityId]);

            return $id;
        });

        return $this->show($legalEntityId) + ['id' => $id];
    }

    /** @return array<string, mixed> */
    public function upload(string $userId, ?string $legalEntityId, mixed $kind, mixed $file): array
    {
        $this->entity($legalEntityId);
        if (! is_string($kind) || ! isset(self::ASSET_KINDS[$kind])) {
            throw self::invalid('kind', (string) trans('white_label.errors.invalid', ['field' => 'kind']));
        }
        if (! $file instanceof UploadedFile || ! $file->isValid()) {
            throw self::invalid('file', (string) trans('white_label.errors.file'));
        }
        if (! in_array((string) $file->getMimeType(), self::IMAGE_MIMES, true)) {
            throw self::invalid('file', (string) trans('white_label.errors.image_type'));
        }
        if ($file->getSize() > (int) config('white_label.max_asset_bytes', 1048576)) {
            throw self::invalid('file', (string) trans('white_label.errors.image_size'));
        }
        $stored = $this->files->upload($file, $file->getClientOriginalName(), (string) $file->getMimeType(), null, $userId, StoredFile::CLASSIFICATION_PUBLIC);
        $column = self::ASSET_KINDS[$kind];
        $row = $this->resolver->row($legalEntityId);
        DB::transaction(function () use ($row, $column, $stored, $legalEntityId, $kind): void {
            if ($row === null) {
                $id = (string) DB::table('tenant_brandings')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'legal_entity_id' => $legalEntityId,
                    $column => $stored->id, 'published_at' => now()]);
            } else {
                $id = (string) $row->id;
                DB::table('tenant_brandings')->where('id', $id)->update([$column => $stored->id, 'published_at' => now()]);
            }
            $this->audit->record('branding.asset_uploaded', 'TenantBranding', $id, null, ['kind' => $kind, 'file_id' => $stored->id]);
        });

        return $this->show($legalEntityId);
    }

    /**
     * Marca aplicada para el host (pantalla de inicio de sesión, portal, armazón).
     *
     * @return array<string, mixed>
     */
    public function public(?string $host, Domains $domains, bool $enabled = true): array
    {
        if (TenancyScope::current() === null || ! $enabled) {
            return ['branded' => false, 'product_name' => null, 'primary_color' => null, 'accent_color' => null, 'login_message' => null,
                'hide_product_brand' => false, 'logo_url' => null, 'logo_dark_url' => null, 'favicon_url' => null, 'theme_tokens' => null,
                'canonical_host' => null, 'redirect' => false];
        }
        $b = $this->resolver->effective();
        $canonical = $domains->canonicalHost();
        $host = $host === null ? null : mb_strtolower($host);

        return ['branded' => $b['branded'], 'product_name' => $b['product_name'], 'primary_color' => $b['primary_color'], 'accent_color' => $b['accent_color'],
            'login_message' => $b['login_message'], 'hide_product_brand' => $b['hide_product_brand'],
            'logo_url' => $b['logo_file_id'] === null ? null : '/api/v1/public/branding/logo?kind=logo',
            'logo_dark_url' => $b['logo_dark_file_id'] === null ? null : '/api/v1/public/branding/logo?kind=logo_dark',
            'favicon_url' => $b['favicon_file_id'] === null ? null : '/api/v1/public/branding/logo?kind=favicon',
            'theme_tokens' => $b['theme_tokens'], 'canonical_host' => $canonical,
            'redirect' => $canonical !== null && $host !== null && $host !== $canonical && $domains->isOwnDomain($host)];
    }

    /** @return array{mime: string, contents: string}|null */
    public function asset(mixed $kind): ?array
    {
        if (TenancyScope::current() === null || ! is_string($kind) || ! isset(self::ASSET_KINDS[$kind])) {
            return null;
        }
        $b = $this->resolver->effective();
        $id = $b[self::ASSET_KINDS[$kind]] ?? null;

        return $id === null ? null : $this->files->publicContents((string) $id);
    }

    // ---------- Internos ----------

    private function requireFeature(string $code): void
    {
        if (! $this->features->enabled($code)) {
            throw new AyniException('plan_feature_required', 403, (string) trans('white_label.errors.plan_feature', ['feature' => (string) trans('white_label.features.'.str_replace('.', '_', $code))]),
                [], ['feature' => $code]);
        }
    }

    private function entity(?string $legalEntityId): void
    {
        if ($legalEntityId !== null && ! DB::table('legal_entities')->where('id', $legalEntityId)->whereNull('deleted_at')->exists()) {
            throw self::invalid('legal_entity_id', (string) trans('white_label.errors.legal_entity'));
        }
    }

    private function minContrast(?string $legalEntityId): float
    {
        $v = $this->parameters->value('marca.contraste_minimo', $legalEntityId);

        return is_numeric($v) ? (float) $v : 1.0;
    }

    private function text(mixed $v, string $field, int $max): ?string
    {
        if ($v === null || (is_string($v) && trim($v) === '')) {
            return null;
        }
        if (! is_string($v) || mb_strlen(trim($v)) > $max) {
            throw self::invalid($field, (string) trans('white_label.errors.invalid', ['field' => $field]));
        }

        return trim($v);
    }

    private function color(mixed $v, string $field): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (! is_string($v) || ! preg_match('/^#[0-9A-Fa-f]{6}$/', $v)) {
            throw self::invalid($field, (string) trans('white_label.errors.color'));
        }

        return strtoupper($v);
    }

    /** @return array<string, string> */
    private function tokens(string $primary, ?string $accent, ?string $legalEntityId): array
    {
        $min = $this->minContrast($legalEntityId);

        return ['primary' => $primary, 'primary_foreground' => self::LIGHT_TEXT,
            'primary_dark' => self::adjust($primary, self::DARK_SURFACE, $min, 1),
            'accent' => $accent ?? $primary, 'accent_dark' => self::adjust($accent ?? $primary, self::DARK_SURFACE, $min, 1)];
    }

    /** Relación de contraste WCAG 2.1 entre dos colores. */
    public static function contrast(string $a, string $b): float
    {
        $la = self::luminance($a);
        $lb = self::luminance($b);

        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    /**
     * Oscurece ($direction -1) o aclara (+1) el color hasta alcanzar el contraste mínimo contra $against.
     */
    public static function adjust(string $color, string $against, float $min, int $direction): string
    {
        [$r, $g, $b] = self::rgb($color);
        for ($i = 0; $i < 100 && self::contrast(sprintf('#%02X%02X%02X', $r, $g, $b), $against) < $min; $i++) {
            if ($direction < 0) {
                [$r, $g, $b] = [(int) max(0, floor($r * 0.95)), (int) max(0, floor($g * 0.95)), (int) max(0, floor($b * 0.95))];
            } else {
                [$r, $g, $b] = [(int) min(255, ceil($r + (255 - $r) * 0.08)), (int) min(255, ceil($g + (255 - $g) * 0.08)), (int) min(255, ceil($b + (255 - $b) * 0.08))];
            }
        }

        return sprintf('#%02X%02X%02X', $r, $g, $b);
    }

    private static function luminance(string $hex): float
    {
        $channels = array_map(function (int $c): float {
            $s = $c / 255;

            return $s <= 0.03928 ? $s / 12.92 : (($s + 0.055) / 1.055) ** 2.4;
        }, self::rgb($hex));

        return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
    }

    /** @return array{0: int, 1: int, 2: int} */
    private static function rgb(string $hex): array
    {
        $h = ltrim($hex, '#');

        return [(int) hexdec(substr($h, 0, 2)), (int) hexdec(substr($h, 2, 2)), (int) hexdec(substr($h, 4, 2))];
    }

    public static function invalid(string $field, string $message): AyniException
    {
        return new AyniException('validation_failed', 422, $message, [['field' => $field, 'rule' => 'invalid', 'message' => $message]]);
    }
}
