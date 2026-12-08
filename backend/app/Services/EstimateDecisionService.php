<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\DocumentType;
use App\Enums\EstimateDirectiveStatus;
use App\Enums\EstimateProtocolStatus;
use App\Enums\EstimateStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\CableLine;
use App\Models\DismantlingEstimateVersion;
use App\Models\EstimateDirective;
use App\Models\EstimateProtocol;
use App\Models\User;
use App\Support\Format;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * From the feasibility analysis to a decision on paper: the commission protocol (bayonnoma) and the order (buyruq)
 * generated from it. The system drafts the texts from the estimate's figures; people edit, print and sign them.
 * A protocol is final once the estimate is approved and its signed scan is attached; an order once it is registered
 * with its number, date and signed scan. Nothing is deleted: a draft is cancelled with a reason.
 */
final class EstimateDecisionService
{
    public const VARIANTS = ['own', 'contractor', 'exchange', 'leave'];

    /** Last point of every protocol: the order is drafted from it (and is not itself an item of the order). */
    public const DIRECTIVE_POINT = 'Mazkur bayonnoma asosida buyruq loyihasi tayyorlansin.';

    public const CONTROL_ITEM = "Mazkur buyruq ijrosini nazorat qilishni o'z zimmamda qoldiraman.";

    private const MIN_MEMBERS = 3;

    public function __construct(
        private readonly FeasibilityService $feasibility,
        private readonly SequenceService $sequences,
        private readonly AuditLogger $audit,
    ) {}

    // ── Protocol ────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $data */
    public function createProtocol(DismantlingEstimateVersion $version, array $data, User $user): EstimateProtocol
    {
        $version->loadMissing('estimate.organization');
        if ($version->snapshot === null || $version->calculated_at === null) {
            throw new BusinessRuleException('Avval smetani hisoblang: bayonnoma smeta raqamlari asosida tuziladi.', rule: 'estimate_not_calculated');
        }
        if ($version->status === EstimateStatus::Superseded) {
            throw new BusinessRuleException("Eskirgan versiya bo'yicha bayonnoma tuzilmaydi: amaldagi versiyani oching.", rule: 'invalid_status');
        }
        $active = EstimateProtocol::query()->where('version_id', $version->id)->whereIn('status', [EstimateProtocolStatus::Draft, EstimateProtocolStatus::Signed])->first();
        if ($active !== null) {
            throw new BusinessRuleException("Bu versiya bo'yicha bayonnoma bor ({$active->number}). Yangisini tuzish uchun loyihani bekor qiling.", rule: 'protocol_exists');
        }

        $analysis = $this->feasibility->analyse($version);
        $chosen = $data['chosen_variant'] ?? $analysis['recommended'];
        $protocol = DB::transaction(fn () => EstimateProtocol::query()->create([
            'number' => $this->sequences->next('BN', 4),
            'estimate_id' => $version->estimate_id,
            'version_id' => $version->id,
            'organization_id' => $version->estimate->organization_id,
            'status' => EstimateProtocolStatus::Draft,
            'meeting_date' => $data['meeting_date'] ?? now()->toDateString(),
            'place' => $data['place'] ?? $version->estimate->organization?->address,
            // The preparer is usually the secretary; the commission is completed before signing
            'members' => $data['members'] ?? [['full_name' => $user->name, 'position' => $user->position, 'role' => 'secretary', 'opinion' => 'agree', 'note' => null]],
            'agenda' => $this->agenda($version),
            'heard' => $this->heard($version, $analysis),
            'analysis' => $this->frozen($analysis),
            'recommended_variant' => $analysis['recommended'],
            'chosen_variant' => $chosen,
            'decision_reason' => $data['decision_reason'] ?? null,
            'decisions' => $chosen === null ? [self::DIRECTIVE_POINT] : $this->decisionPoints($chosen, $version, $analysis),
            'created_by' => $user->id,
        ]));
        $this->audit->log('estimate_protocol_created', $protocol, null, ['number' => $protocol->number, 'version_id' => $version->id, 'chosen_variant' => $chosen]);

        return $protocol;
    }

    /** @param array<string, mixed> $data */
    public function updateProtocol(EstimateProtocol $protocol, array $data, User $user): EstimateProtocol
    {
        $this->assertProtocolDraft($protocol);
        $old = $protocol->only(array_keys($data));
        // Choosing another variant rewrites the decision points, unless they are sent edited
        if (array_key_exists('chosen_variant', $data) && $data['chosen_variant'] !== $protocol->chosen_variant && ! array_key_exists('decisions', $data)) {
            $data['decisions'] = $data['chosen_variant'] === null
                ? [self::DIRECTIVE_POINT]
                : $this->decisionPoints($data['chosen_variant'], $this->versionOf($protocol), $protocol->analysis);
        }
        $protocol->update($data);
        $this->audit->log('estimate_protocol_updated', $protocol, $old, $protocol->only(array_keys($data)));

        return $protocol;
    }

    /** Takes the estimate's current figures again (after a recalculation) and redrafts the texts made from them. */
    public function refreshProtocol(EstimateProtocol $protocol, User $user): EstimateProtocol
    {
        $this->assertProtocolDraft($protocol);
        $version = $this->versionOf($protocol);
        $analysis = $this->feasibility->analyse($version);
        $chosen = $protocol->chosen_variant ?? $analysis['recommended'];
        $protocol->update([
            'agenda' => $this->agenda($version),
            'heard' => $this->heard($version, $analysis),
            'analysis' => $this->frozen($analysis),
            'recommended_variant' => $analysis['recommended'],
            'chosen_variant' => $chosen,
            'decisions' => $chosen === null ? [self::DIRECTIVE_POINT] : $this->decisionPoints($chosen, $version, $analysis),
        ]);
        $this->audit->log('estimate_protocol_refreshed', $protocol, null, ['recommended_variant' => $analysis['recommended']]);

        return $protocol;
    }

    public function signProtocol(EstimateProtocol $protocol, User $user): EstimateProtocol
    {
        $this->assertProtocolDraft($protocol);
        $errors = $this->protocolIssues($protocol);
        if ($errors !== []) {
            throw new BusinessRuleException('Bayonnomani imzolangan deb qayd etib bo\'lmaydi: '.collect($errors)->flatten()->join(' '), $errors, 'protocol_incomplete');
        }

        $protocol->update(['status' => EstimateProtocolStatus::Signed, 'signed_at' => now(), 'signed_by' => $user->id]);
        $this->audit->log('estimate_protocol_signed', $protocol, ['status' => 'draft'], ['status' => 'signed', 'chosen_variant' => $protocol->chosen_variant]);

        return $protocol;
    }

    /**
     * What still keeps a draft protocol from being signed (shown to the user as a checklist).
     *
     * @return array<string, list<string>>
     */
    public function protocolIssues(EstimateProtocol $protocol): array
    {
        $version = $this->versionOf($protocol);
        $errors = [];
        if ($version->status !== EstimateStatus::Approved) {
            $errors['version'][] = "Bayonnoma tasdiqlangan smeta bo'yicha imzolanadi: avval smetani tekshiruv va tasdiqdan o'tkazing.";
        } elseif ($this->fingerprint($this->feasibility->analyse($version)) !== $this->fingerprint($protocol->analysis)) {
            $errors['analysis'][] = "Smeta raqamlari bayonnoma tayyorlangandan keyin o'zgargan: \"Smeta raqamlaridan yangilash\" ni bosing va matnni qayta ko'rib chiqing.";
        }
        $errors = [...$errors, ...$this->membersErrors($protocol->members ?? [])];
        $variant = collect($protocol->analysis['variants'] ?? [])->firstWhere('key', $protocol->chosen_variant);
        if ($protocol->chosen_variant === null) {
            $errors['chosen_variant'][] = 'Komissiya qarorini (variantni) tanlang.';
        } elseif ($variant === null || $variant['verdict'] === 'not_entered') {
            $errors['chosen_variant'][] = "Tanlangan variant bo'yicha ma'lumot kiritilmagan: smetaning variant ma'lumotlarini to'ldiring.";
        }
        if ($protocol->chosen_variant !== null && $protocol->recommended_variant !== null && $protocol->chosen_variant !== $protocol->recommended_variant
            && mb_strlen(trim((string) $protocol->decision_reason)) < 10) {
            $errors['decision_reason'][] = 'Qaror tizim tavsiyasidan farq qiladi: komissiya asosini yozing.';
        }
        if (collect($protocol->decisions ?? [])->filter(fn ($d) => trim((string) $d) !== '')->isEmpty()) {
            $errors['decisions'][] = 'Qaror bandlarini kiriting.';
        }
        if (! $protocol->documents()->whereNull('voided_at')->where('type', DocumentType::CommissionProtocol->value)->exists()) {
            $errors['document'][] = 'Imzolangan bayonnoma nusxasini (skan) "Komissiya bayonnomasi" turi bilan biriktiring.';
        }

        return $errors;
    }

    public function cancelProtocol(EstimateProtocol $protocol, string $reason, User $user): EstimateProtocol
    {
        $this->assertProtocolDraft($protocol);
        $protocol->update(['status' => EstimateProtocolStatus::Cancelled, 'cancelled_at' => now(), 'cancelled_by' => $user->id, 'cancel_reason' => $reason]);
        $this->audit->log('estimate_protocol_cancelled', $protocol, ['status' => 'draft'], ['status' => 'cancelled'], $reason);

        return $protocol;
    }

    // ── Order ───────────────────────────────────────────────────────────────

    /** Draft order from a signed protocol: its decision points become the items of the order. */
    public function createDirective(EstimateProtocol $protocol, User $user): EstimateDirective
    {
        if ($protocol->status !== EstimateProtocolStatus::Signed) {
            throw new BusinessRuleException('Buyruq faqat imzolangan bayonnoma asosida tayyorlanadi.', rule: 'protocol_not_signed');
        }
        $active = $protocol->directives()->whereIn('status', [EstimateDirectiveStatus::Draft, EstimateDirectiveStatus::Issued])->first();
        if ($active !== null) {
            throw new BusinessRuleException("Bu bayonnoma bo'yicha buyruq bor. Yangisini tayyorlash uchun loyihani bekor qiling.", rule: 'directive_exists');
        }
        $protocol->loadMissing(['estimate.organization', 'version']);
        $organization = $protocol->estimate->organization;
        $items = collect($protocol->decisions)
            ->map(fn ($d) => trim((string) $d))
            ->filter(fn ($d) => $d !== '' && $d !== self::DIRECTIVE_POINT)
            ->map(fn ($d) => ['text' => $d, 'responsible' => null, 'deadline' => null])
            ->push(['text' => self::CONTROL_ITEM, 'responsible' => null, 'deadline' => null])
            ->values()->all();

        $directive = EstimateDirective::query()->create([
            'protocol_id' => $protocol->id,
            'estimate_id' => $protocol->estimate_id,
            'organization_id' => $protocol->organization_id,
            'status' => EstimateDirectiveStatus::Draft,
            'place' => $protocol->place,
            'title' => $this->directiveTitle($protocol),
            'preamble' => $this->preamble($protocol),
            'items' => $items,
            'basis' => $this->protocolReference($protocol).'; '.$protocol->estimate->number.' smetasi ('.$this->versionOf($protocol)->version_no.'-versiya).',
            'signer_position' => $organization === null ? 'Rahbar' : 'Boshqarma boshlig\'i',
            'created_by' => $user->id,
        ]);
        $this->audit->log('estimate_directive_created', $directive, null, ['protocol' => $protocol->number, 'title' => $directive->title]);

        return $directive;
    }

    /** @param array<string, mixed> $data */
    public function updateDirective(EstimateDirective $directive, array $data, User $user): EstimateDirective
    {
        $this->assertDirectiveDraft($directive);
        $old = $directive->only(array_keys($data));
        $directive->update($data);
        $this->audit->log('estimate_directive_updated', $directive, $old, $directive->only(array_keys($data)));

        return $directive;
    }

    /** @param array{number: string, order_date: string} $data */
    public function issueDirective(EstimateDirective $directive, array $data, User $user): EstimateDirective
    {
        $this->assertDirectiveDraft($directive);
        $errors = $this->directiveIssues($directive);
        $protocol = $directive->protocol;
        if ($protocol->meeting_date !== null && $data['order_date'] < $protocol->meeting_date->toDateString()) {
            $errors['order_date'][] = 'Buyruq sanasi bayonnoma sanasidan oldin bo\'lmaydi.';
        }
        $duplicate = EstimateDirective::query()->where('status', EstimateDirectiveStatus::Issued)
            ->where('number', $data['number'])->whereYear('order_date', substr($data['order_date'], 0, 4))
            ->where(fn ($q) => $directive->organization_id === null ? $q->whereNull('organization_id') : $q->where('organization_id', $directive->organization_id))
            ->exists();
        if ($duplicate) {
            $errors['number'][] = "Shu yilda bu raqamli buyruq ro'yxatga olingan.";
        }
        if ($errors !== []) {
            throw new BusinessRuleException("Buyruqni ro'yxatga olib bo'lmaydi: ".collect($errors)->flatten()->join(' '), $errors, 'directive_incomplete');
        }

        $directive->update([...$data, 'status' => EstimateDirectiveStatus::Issued, 'issued_at' => now(), 'issued_by' => $user->id]);
        $this->audit->log('estimate_directive_issued', $directive, ['status' => 'draft'], ['status' => 'issued', 'number' => $data['number'], 'order_date' => $data['order_date']]);

        return $directive;
    }

    /**
     * What still keeps a draft order from being registered, apart from its number and date (given at registration).
     *
     * @return array<string, list<string>>
     */
    public function directiveIssues(EstimateDirective $directive): array
    {
        $errors = [];
        if (trim((string) $directive->signer_name) === '') {
            $errors['signer_name'][] = 'Buyruqni imzolagan rahbarni kiriting.';
        }
        if (collect($directive->items ?? [])->filter(fn ($i) => trim((string) ($i['text'] ?? '')) !== '')->isEmpty()) {
            $errors['items'][] = 'Buyruq bandlarini kiriting.';
        }
        if (! $directive->documents()->whereNull('voided_at')->whereIn('type', [DocumentType::CompanyOrder->value, DocumentType::UztransgazOrder->value])->exists()) {
            $errors['document'][] = "Imzolangan buyruq nusxasini (skan) \"Urganchtransgaz MCHJ ichki buyrug'i\" turi bilan biriktiring.";
        }

        return $errors;
    }

    public function cancelDirective(EstimateDirective $directive, string $reason, User $user): EstimateDirective
    {
        $this->assertDirectiveDraft($directive);
        $directive->update(['status' => EstimateDirectiveStatus::Cancelled, 'cancelled_at' => now(), 'cancelled_by' => $user->id, 'cancel_reason' => $reason]);
        $this->audit->log('estimate_directive_cancelled', $directive, ['status' => 'draft'], ['status' => 'cancelled'], $reason);

        return $directive;
    }

    // ── Texts ───────────────────────────────────────────────────────────────

    private function agenda(DismantlingEstimateVersion $version): string
    {
        $e = $version->estimate;

        return "{$e->number} «{$e->title}» smetasi ({$version->version_no}-versiya) bo'yicha ".$this->objectText($version)
            ." demontaj qilish yoki joyida qoldirishning iqtisodiy maqsadga muvofiqligini ko'rib chiqish va bajarish variantini tanlash.";
    }

    /** "Eshitildi": what the preparer reported, from the analysis — every figure is the estimate's own. @param array<string, mixed> $a */
    private function heard(DismantlingEstimateVersion $version, array $a): string
    {
        $preparer = $version->preparer?->name ?? $version->estimate->creator?->name ?? 'Smeta tayyorlovchisi';
        $currency = $a['currency'];
        $variants = collect($a['variants'])->map(fn ($v) => $v['label'].' — '.$this->variantNet($v, $currency))->join('; ');
        // The last conclusion is the general disclaimer; the recommendation is stated separately
        $conclusions = collect($a['conclusions'])->reject(fn ($c) => $c === $a['recommendation'] || str_starts_with($c, 'Bu hisob-kitob taxminiy'))->values();

        return collect([
            "{$preparer} ({$version->estimate->number} smetasi bo'yicha) ma'lumot berdi:",
            ...$conclusions->map(fn ($c) => '— '.$c),
            "— Variantlar bo'yicha sof natija: {$variants}.",
            '— '.$a['recommendation'],
        ])->join("\n");
    }

    /**
     * Decision points for the chosen variant, from the estimate's figures. The commission edits them as needed.
     *
     * @param  array<string, mixed>  $a
     * @return list<string>
     */
    public function decisionPoints(string $variant, DismantlingEstimateVersion $version, array $a): array
    {
        $object = $this->objectText($version);
        $org = $version->estimate->organization?->name;
        $estimate = $version->estimate->number." smetasi ({$version->version_no}-versiya)";
        $currency = $a['currency'];
        $v = collect($a['variants'])->keyBy('key');
        $materials = collect($a['materials'] ?? [])->filter(fn ($m) => $m['value'] === null || (float) $m['value'] > 0)->pluck('name')->join(', ');
        $complex = collect($a['segments'] ?? [])->where('is_complex', true)->pluck('segment_code');
        $safety = 'Demontaj ishlari ekspluatatsiya va sanoat xavfsizligi xizmatlari bilan kelishilgan holda, naryad-dopusk asosida bajarilsin.'
            .($complex->isNotEmpty() ? ' Murakkab uchastkalarda ('.$complex->join(', ').') ishlar mutaxassislar ko\'rigidan so\'ng boshlansin.' : '');
        $warehouse = 'Demontaj qilingan kabel'.($materials !== '' ? " va undan ajratilgan materiallar ({$materials})" : '').' tortilib, dalolatnoma bilan omborga topshirilsin.';
        $own = $v['own'] ?? null;

        $points = match ($variant) {
            'own' => [
                "{$object} ".($org ? "{$org} " : '')."o'z kuchi bilan (xo'jalik usulida) demontaj qilinsin. {$estimate} bo'yicha xarajat — "
                    .$this->range($own['cost_lo'] ?? null, $own['cost_hi'] ?? null, $currency).', kutilayotgan material qiymati — '
                    .$this->range($own['income_lo'] ?? null, $own['income_hi'] ?? null, $currency).'.',
                $safety,
                $warehouse,
                'Demontaj xarajatlari tasdiqlangan hujjatlar asosida hisobga olinsin; smeta va fakt natijalari taqqoslab borilsin.',
            ],
            'contractor' => [
                "{$object} pudratchi tashkilot orqali demontaj qilinsin. 1 kabel-metr narxi "
                    .$this->money($a['inputs']['contractor_price_per_m'] ?? null, $currency).' dan oshmasin'
                    .(($a['inputs']['contractor_price_source'] ?? null) ? " (asos: {$a['inputs']['contractor_price_source']})" : '')
                    .'; pudratchi amaldagi xarid tartibiga muvofiq tanlansin.',
                $safety.' Pudratchi ishlari bizning mas\'ul xodimimiz nazoratida bajarilsin.',
                $warehouse,
                'Pudratchi bilan hisob-kitob shartnoma va bajarilgan ishlar dalolatnomasi asosida amalga oshirilsin; smeta va fakt natijalari taqqoslab borilsin.',
            ],
            'exchange' => array_values(array_filter([
                "{$object} joyida turgan holda, demontajni xaridor o'z hisobidan bajarishi sharti bilan birja savdosiga chiqarilsin."
                    .($a['exchange']['start_price'] !== null
                        ? " Taxminiy boshlang'ich narx — ".($a['exchange']['start_price_exact'] ? '' : 'kamida ').$this->money($a['exchange']['start_price'], $currency)
                            .' ('.$this->money($a['exchange']['start_price_per_m'], $currency).' 1 kabel-metr uchun).'
                        : ''),
                $this->blockers($a),
                "Lot hujjatlari tayyorlansin: kabelning aloqa tizimida ishlatilmasligi to'g'risidagi dalolatnoma, uzunlik va material tarkibi ma'lumotlari, trassa sxemasi.",
                'Xaridor demontaj ishlarini ekspluatatsiya xizmati ruxsati va naryad-dopusk asosida, bizning nazoratimizda bajarsin; gaz quvuri yaqinidagi ishlar alohida kelishilsin.',
                'Birja savdosini o\'tkazish tartibi va hujjatlari amaldagi qonunchilik va kompaniya tartibiga muvofiq rasmiylashtirilsin.',
            ])),
            'leave' => array_values(array_filter([
                "{$object} demontaj qilinmasin va joyida qoldirilsin"
                    .($a['own_verdict'] === 'unprofitable' && $a['per_metre']['net'] !== null
                        ? ': material qiymati demontaj xarajatini qoplamaydi (1 kabel-metrga '.$this->money($a['per_metre']['net'], $currency).').'
                        : '.'),
                'Joyida qoldirilgan kabel reyestrda qaror va asos hujjat bilan qayd etilsin; uning holati muntazam nazorat qilinsin'
                    .(($a['inputs']['leave_annual_cost'] ?? null) ? ' (yillik nazorat xarajati — '.$this->money($a['inputs']['leave_annual_cost'], $currency).')' : '').'.',
                $this->reviewCondition($a, $currency),
            ])),
            default => [],
        };

        return [...$points, self::DIRECTIVE_POINT];
    }

    private function directiveTitle(EstimateProtocol $protocol): string
    {
        $lines = $this->lineNumbers($this->versionOf($protocol));
        $object = $lines->count() === 1 ? $lines->first().' aloqa kabel liniyasini' : $lines->join(', ').' aloqa kabel liniyalarini';

        return match ($protocol->chosen_variant) {
            'own' => "{$object} o'z kuchi bilan demontaj qilish to'g'risida",
            'contractor' => "{$object} pudratchi orqali demontaj qilish to'g'risida",
            'exchange' => "{$object} birja savdosiga chiqarish to'g'risida",
            'leave' => "{$object} joyida qoldirish to'g'risida",
            default => "{$object} bo'yicha",
        };
    }

    private function preamble(EstimateProtocol $protocol): string
    {
        $version = $this->versionOf($protocol);
        $approved = $version->approved_at ? ', '.$version->approved_at->format('d.m.Y').' da tasdiqlangan' : '';

        return $this->protocolReference($protocol)." hamda {$protocol->estimate->number} smetasi ({$version->version_no}-versiya{$approved}) asosida, "
            ."aloqa tizimida ishlatilmaydigan kabel liniyalari bo'yicha iqtisodiy asoslangan qaror ijrosini ta'minlash maqsadida";
    }

    private function protocolReference(EstimateProtocol $protocol): string
    {
        $who = $protocol->estimate->organization?->name;

        return ($who ? "{$who} komissiyasining " : 'Komissiyaning ').$protocol->meeting_date->format('d.m.Y')." dagi {$protocol->number}-sonli bayonnomasi";
    }

    /** "KL-2026-00002 «DEMO aloqa kabeli liniyasi №2» kabel liniyasi (3 ta uchastka, 4 kabel, 10 068 kabel-m)". */
    private function objectText(DismantlingEstimateVersion $version): string
    {
        $lines = $this->lineNumbers($version);
        $names = CableLine::query()->whereIn('registry_number', $lines)->pluck('name', 'registry_number');
        $totals = $version->snapshot['totals'] ?? [];
        $list = $lines->map(fn ($n) => isset($names[$n]) ? "{$n} «{$names[$n]}»" : $n)->join(', ');
        $remaining = $totals['remaining_m'] ?? null;

        return $list.($lines->count() === 1 ? ' kabel liniyasi' : ' kabel liniyalari')
            .' ('.($totals['segments_count'] ?? 0).' ta uchastka, '.($totals['cable_count'] ?? 0).' kabel'
            .($remaining !== null ? ', demontaj uchun qolgan '.Format::number($remaining, 0).' kabel-m' : '').')';
    }

    /** @return Collection<int, string> */
    private function lineNumbers(DismantlingEstimateVersion $version): Collection
    {
        return collect($version->snapshot['cables'] ?? [])->pluck('line_registry_number')->filter()->unique()->values();
    }

    /** @param array<string, mixed> $a */
    private function blockers(array $a): ?string
    {
        $blockers = collect($a['exchange']['checklist'] ?? [])->where('status', 'blocker');

        return $blockers->isEmpty() ? null : 'Savdoga chiqarishdan oldin bartaraf etilsin: '.$blockers->map(fn ($c) => $c['label'].' ('.$c['detail'].')')->join('; ').'.';
    }

    /** @param array<string, mixed> $a */
    private function reviewCondition(array $a, string $currency): string
    {
        $b = $a['break_even'] ?? null;
        if ($b !== null && ($b['value_complete'] ?? false) && $b['price_change_percent'] !== null && $b['price_change_percent'] > 0) {
            return 'Material narxlari kamida '.Format::number($b['price_change_percent'], 1).' % oshganda yoki 1 kabel-metr demontaj xarajati '
                .$this->money($b['max_cost_per_m'], $currency).' gacha kamayganda masala qayta ko\'rib chiqilsin.';
        }

        return 'Material narxlari yoki demontaj xarajati sezilarli o\'zgarganda masala qayta ko\'rib chiqilsin.';
    }

    /** @param array<string, mixed> $v */
    private function variantNet(array $v, string $currency): string
    {
        if ($v['verdict'] === 'not_entered') {
            return "ma'lumot kiritilmagan";
        }
        if ($v['net_exact'] && $v['net_lo'] !== null) {
            return $this->money($v['net_lo'], $currency);
        }

        return $this->range($v['net_lo'], $v['net_hi'], $currency);
    }

    private function range(?string $lo, ?string $hi, string $currency): string
    {
        return match (true) {
            $lo === null && $hi === null => "noma'lum",
            $hi === null => 'kamida '.$this->money($lo, $currency),
            $lo === null => 'ko\'pi bilan '.$this->money($hi, $currency),
            $lo === $hi => $this->money($lo, $currency),
            default => $this->money($lo, $currency).' — '.$this->money($hi, $currency),
        };
    }

    private function money(?string $value, string $currency): string
    {
        return $value === null ? "noma'lum" : Format::number($value, 2).' '.($currency === 'UZS' ? "so'm" : $currency);
    }

    // ── Checks ──────────────────────────────────────────────────────────────

    /** @param list<array<string, mixed>> $members @return array<string, list<string>> */
    private function membersErrors(array $members): array
    {
        $members = collect($members)->filter(fn ($m) => trim((string) ($m['full_name'] ?? '')) !== '');
        $errors = [];
        if ($members->where('role', 'chair')->count() !== 1) {
            $errors[] = 'Komissiya raisi bitta bo\'lishi kerak.';
        }
        if ($members->where('role', 'secretary')->isEmpty()) {
            $errors[] = 'Kotibni kiriting.';
        }
        if ($members->count() < self::MIN_MEMBERS) {
            $errors[] = 'Komissiya kamida '.self::MIN_MEMBERS.' kishidan iborat bo\'lishi kerak.';
        }
        if ($members->contains(fn ($m) => ($m['opinion'] ?? 'agree') === 'dissent' && trim((string) ($m['note'] ?? '')) === '')) {
            $errors[] = "Qarshi fikr bildirgan a'zoning alohida fikrini yozing.";
        }

        return $errors === [] ? [] : ['members' => $errors];
    }

    /**
     * The analysis kept with the protocol: everything shown in it, without the bulky sensitivity table.
     *
     * @param  array<string, mixed>  $analysis
     * @return array<string, mixed>
     */
    private function frozen(array $analysis): array
    {
        return collect($analysis)->except(['sensitivity'])->all();
    }

    /**
     * Figures a signed protocol must agree with. The stored copy has been through a JSON column (MySQL reorders
     * object keys), so keys are sorted and scalars compared as text.
     *
     * @param  array<string, mixed>  $a
     */
    private function fingerprint(array $a): string
    {
        $text = fn ($x) => $x === null ? null : (is_bool($x) ? ($x ? '1' : '0') : (string) $x);
        $perMetre = collect($a['per_metre'] ?? [])->except('alternative')->map($text)->sortKeys()->all();

        return json_encode([
            'per_metre' => $perMetre,
            'variants' => collect($a['variants'] ?? [])->map(fn ($v) => array_map($text, [$v['key'], $v['net_lo'], $v['net_hi'], $v['verdict']]))->all(),
            'recommended' => $a['recommended'] ?? null,
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * The whole version row: lists and presenters eager-load only a few of its columns, and an analysis made from
     * such a partial model would silently lose the snapshot (no length, no per-metre figures).
     */
    private function versionOf(EstimateProtocol $protocol): DismantlingEstimateVersion
    {
        $version = $protocol->version;
        if ($version === null || ! array_key_exists('snapshot', $version->getAttributes())) {
            $version = $protocol->version()->firstOrFail();
            $protocol->setRelation('version', $version);
        }

        return $version;
    }

    private function assertProtocolDraft(EstimateProtocol $protocol): void
    {
        if (! $protocol->isDraft()) {
            throw new BusinessRuleException("Bayonnoma o'zgartirilmaydi ({$protocol->status->label()}).", rule: 'protocol_locked');
        }
    }

    private function assertDirectiveDraft(EstimateDirective $directive): void
    {
        if (! $directive->isDraft()) {
            throw new BusinessRuleException("Buyruq o'zgartirilmaydi ({$directive->status->label()}).", rule: 'directive_locked');
        }
    }
}
