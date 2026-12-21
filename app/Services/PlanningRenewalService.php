<?php

namespace App\Services;

use App\Enums\GuideExperienceStatusEnum;
use App\Enums\ReservationStatus;
use App\Models\ExperiencePlannings;
use App\Models\ExperienceSchedules;
use App\Models\GuideExperience;
use App\Models\Reservation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Renouvellement des créneaux, côté admin.
 *
 * Même logique que App\Services\PlanningRenewalService de l'API (meet-pe-backend) : mêmes colonnes
 * (renewal_mode, season_months, planning_horaires, experience_plannings.is_auto), même règle, même génération.
 * Toute modification de la génération doit être faite dans les deux projets.
 *
 * En plus, pour les expériences créées avant le renouvellement (souvent hors ligne) :
 *  - detect()  : propose un rythme et les jours / horaires à partir des créneaux passés ;
 *  - apply()   : enregistre le rythme choisi par l'admin, crée les créneaux sur 12 mois, remet en ligne si demandé.
 * Ensuite, le job nocturne de l'API (experiences:generate-plannings) prolonge les créneaux comme pour les autres.
 */
class PlanningRenewalService
{
    public const MODE_NONE       = 'none';
    public const MODE_CONTINUOUS = 'continuous';
    public const MODE_SEASONAL   = 'seasonal';
    public const MODE_YEARLY     = 'yearly';

    public const MODES = [self::MODE_NONE, self::MODE_CONTINUOUS, self::MODE_SEASONAL, self::MODE_YEARLY];

    public const MODE_LABELS = [
        self::MODE_CONTINUOUS => 'Chaque semaine, toute l\'année',
        self::MODE_SEASONAL   => 'Chaque semaine, seulement pendant la saison',
        self::MODE_YEARLY     => 'Chaque année, aux mêmes dates',
        self::MODE_NONE       => 'Pas de renouvellement',
    ];

    public const MONTHS = [
        1 => 'Janvier', 2 => 'Février', 3 => 'Mars', 4 => 'Avril', 5 => 'Mai', 6 => 'Juin',
        7 => 'Juillet', 8 => 'Août', 9 => 'Septembre', 10 => 'Octobre', 11 => 'Novembre', 12 => 'Décembre',
    ];

    public const DAYS = [1 => 'Lundi', 2 => 'Mardi', 3 => 'Mercredi', 4 => 'Jeudi', 5 => 'Vendredi', 6 => 'Samedi', 0 => 'Dimanche'];

    /** Fenêtre de créneaux ouverts à la réservation. */
    public const WINDOW_MONTHS = 12;

    /** En mode plage, la règle est prise sur les 5 dernières semaines saisies par le guide. */
    private const PLAGE_RULE_DAYS = 34;

    /** Au-delà, la période n'est pas un départ mais une plage entière (ancien format) : ignorée pour la règle. */
    private const MAX_SPAN_DAYS = 31;

    /** Statuts qui ne bloquent pas un créneau (il peut être supprimé). */
    private const FREE_STATUSES = [
        ReservationStatus::REFUSÉE,
        ReservationStatus::ANNULÉE,
        ReservationStatus::ABANDONED,
    ];

    // ───────────────────────────── Admin ─────────────────────────────

    /**
     * Analyse les créneaux de l'expérience : jours / horaires et dates de la dernière année,
     * avec le nombre d'occurrences, et un rythme proposé.
     *
     * @return array{
     *   anchor: ?string, past_slots: int,
     *   weekly: array<string, array{label: string, count: int}>,
     *   yearly: array<string, array{label: string, count: int}>,
     *   suggested_mode: string, suggested_months: int[], suggested_weekly: string[], suggested_yearly: string[]
     * }
     */
    public function detect(GuideExperience $experience): array
    {
        $slots = $this->ruleSlots($experience);

        $empty = [
            'anchor' => null, 'past_slots' => 0, 'weekly' => [], 'yearly' => [],
            'suggested_mode' => self::MODE_NONE, 'suggested_months' => [], 'suggested_weekly' => [], 'suggested_yearly' => [],
        ];
        if ($slots->isEmpty()) {
            return $empty;
        }

        $anchor     = Carbon::parse($slots->max(fn ($s) => $s[0]));
        $isPlage    = $experience->planning_type === 'hebdomadaire';
        $weeklyFrom = $anchor->copy()->subDays($isPlage ? self::PLAGE_RULE_DAYS : 364);
        $yearlyFrom = $anchor->copy()->subDays(364);

        $weekly = [];
        $yearly = [];
        $dates  = [];
        foreach ($slots as [$day, $dayEnd, $start, $end]) {
            $date = Carbon::parse($day);
            $span = $date->diffInDays(Carbon::parse($dayEnd));
            if ($date->gte($weeklyFrom)) {
                $key = self::itemKey($date->dayOfWeek, $start, $end, $span);
                $weekly[$key]['count'] = ($weekly[$key]['count'] ?? 0) + 1;
                $weekly[$key]['sort']  = (($date->dayOfWeek + 6) % 7) . $start; // lundi en premier
            }
            if ($date->gte($yearlyFrom)) {
                $key = self::itemKey($date->format('m-d'), $start, $end, $span);
                $yearly[$key]['count'] = ($yearly[$key]['count'] ?? 0) + 1;
                $yearly[$key]['sort']  = $date->format('m-d') . $start;
                $dates[$date->toDateString()] = (int) $date->month;
            }
        }

        uasort($weekly, fn ($a, $b) => strcmp($a['sort'], $b['sort']));
        uasort($yearly, fn ($a, $b) => strcmp($a['sort'], $b['sort']));
        foreach ($weekly as $key => &$item) {
            $item = ['label' => self::itemLabel($key), 'count' => $item['count']];
        }
        unset($item);
        foreach ($yearly as $key => &$item) {
            $item = ['label' => self::itemLabel($key), 'count' => $item['count']];
        }
        unset($item);

        // Rythme proposé : peu de dates dans l'année → annuel ; quelques mois seulement → saisonnier ; sinon chaque semaine.
        $months = array_values(array_unique($dates));
        sort($months);
        $mode = match (true) {
            count($dates) <= 6  => self::MODE_YEARLY,
            count($months) <= 8 => self::MODE_SEASONAL,
            default             => self::MODE_CONTINUOUS,
        };

        // Jours / horaires cochés par défaut : ceux qui reviennent (au moins 2 fois), sinon tous.
        $recurring = array_keys(array_filter($weekly, fn ($i) => $i['count'] >= 2));

        return [
            'anchor'           => $anchor->toDateString(),
            'past_slots'       => $slots->count(),
            'weekly'           => $weekly,
            'yearly'           => $yearly,
            'suggested_mode'   => $mode,
            'suggested_months' => $mode === self::MODE_SEASONAL ? $months : [],
            'suggested_weekly' => $recurring ?: array_keys($weekly),
            'suggested_yearly' => array_keys($yearly),
        ];
    }

    /**
     * Transforme le choix de l'admin (jours / horaires cochés, dates annuelles cochées, jours ajoutés)
     * en saisie `planning_horaires` au format de l'app (mode dates), placée juste avant la date de reprise :
     * le prochain créneau généré tombe le jour de la reprise ou après, jamais avant.
     *
     * @param  string[]  $weeklyKeys   clés "jour|début|fin|jours"
     * @param  string[]  $yearlyKeys   clés "mm-jj|début|fin|jours"
     * @param  array<int, array{jour: int|string, heure_debut: string, heure_fin: string}>  $extraWeekly
     */
    public function horairesFromSelection(GuideExperience $experience, string $mode, array $weeklyKeys, array $yearlyKeys, array $extraWeekly = []): array
    {
        $resume   = $this->resumeDate($experience);
        $spanDays = max(0, (int) floor(self::hoursFromDuree($experience->duree) / 24));
        $horaires = [];

        if ($mode === self::MODE_YEARLY) {
            foreach ($yearlyKeys as $key) {
                [$monthDay, $start, $end, $span] = self::parseKey($key);
                [$m, $d] = array_map('intval', explode('-', $monthDay));
                $date = null;
                foreach ([$resume->year, $resume->year - 1] as $year) {
                    if (checkdate($m, $d, $year) && Carbon::create($year, $m, $d)->lt($resume)) {
                        $date = Carbon::create($year, $m, $d);
                        break;
                    }
                }
                if ($date) {
                    $horaires[] = $this->horaire($date, $start, $end, (int) $span);
                }
            }

            return $horaires;
        }

        $items = array_map(fn ($key) => self::parseKey($key), $weeklyKeys);
        foreach ($extraWeekly as $row) {
            if (($row['jour'] ?? '') === '' || empty($row['heure_debut']) || empty($row['heure_fin'])) {
                continue;
            }
            $items[] = [(int) $row['jour'], $this->time($row['heure_debut']), $this->time($row['heure_fin']), $spanDays];
        }

        foreach ($items as [$dow, $start, $end, $span]) {
            $date = $resume->copy()->subDay();
            while ($date->dayOfWeek !== (int) $dow) {
                $date->subDay();
            }
            $horaires[$dow . '|' . $start] = $this->horaire($date, $start, $end, (int) $span);
        }

        return array_values($horaires);
    }

    /**
     * Créneaux qui seraient créés avec ce choix (sans rien enregistrer).
     *
     * @return array<string, array<int, array{0:string,1:string,2:int}>> date de départ => horaires
     */
    public function preview(GuideExperience $experience, string $mode, array $seasonMonths, array $horaires): array
    {
        $draft = clone $experience;
        $draft->renewal_mode      = $mode;
        $draft->season_months     = $mode === self::MODE_SEASONAL ? array_map('intval', $seasonMonths) : null;
        $draft->planning_horaires = $horaires ?: null;

        $existing = $this->futurePlannings($experience)->keyBy('start_date');

        return collect($this->plan($draft))
            ->map(function ($slots, $date) use ($existing) {
                $taken = $existing->get($date)?->schedules->pluck('start_time')->flip() ?? collect();
                return array_values(array_filter($slots, fn ($s) => ! $taken->has($s[0])));
            })
            ->filter()
            ->all();
    }

    /**
     * Enregistre le rythme choisi par l'admin, recrée les créneaux auto et remet l'expérience en ligne si demandé.
     *
     * @return array{created: int, future_days: int, online: bool}
     */
    public function apply(GuideExperience $experience, string $mode, array $seasonMonths, array $horaires, bool $putOnline): array
    {
        return DB::transaction(function () use ($experience, $mode, $seasonMonths, $horaires, $putOnline) {
            $experience->renewal_mode  = $mode;
            $experience->season_months = $mode === self::MODE_SEASONAL ? array_values(array_map('intval', $seasonMonths)) : null;
            if ($mode !== self::MODE_NONE && ! empty($horaires)) {
                $experience->planning_horaires = $horaires;
            }
            $experience->save();

            $this->deleteFreeSlots($experience, Carbon::today(), onlyAuto: true);
            $created = $this->generate($experience);

            $futureDays = ExperiencePlannings::where('experience_id', $experience->id)
                ->where('start_date', '>=', Carbon::today()->toDateString())
                ->whereHas('schedules')
                ->count();

            $online = $experience->getRawOriginal('status') === GuideExperienceStatusEnum::ONLINE->value;
            if ($putOnline && ! $online && $futureDays > 0) {
                $experience->status = GuideExperienceStatusEnum::ONLINE->value;
                $experience->save();
                $online = true;
            }

            return ['created' => $created, 'future_days' => $futureDays, 'online' => $online];
        });
    }

    public static function itemLabel(string $key): string
    {
        [$when, $start, $end, $span] = self::parseKey($key);

        $label = is_numeric($when)
            ? self::DAYS[(int) $when]
            : Carbon::create(2000, ...array_map('intval', explode('-', $when)))->locale('fr')->translatedFormat('d F'); // 2000 : année bissextile (29 février)

        $label .= ' · ' . substr($start, 0, 5) . ' → ' . substr($end, 0, 5);
        if ((int) $span > 0) {
            $label .= ' (fin ' . $span . ' jour' . ((int) $span > 1 ? 's' : '') . ' après)';
        }

        return $label;
    }

    private static function itemKey(int|string $when, string $start, string $end, int $span): string
    {
        return "{$when}|{$start}|{$end}|{$span}";
    }

    /** @return array{0:string,1:string,2:string,3:int} */
    private static function parseKey(string $key): array
    {
        [$when, $start, $end, $span] = explode('|', $key) + [null, null, null, 0];

        return [$when, $start, $end, (int) $span];
    }

    private function horaire(Carbon $date, string $start, string $end, int $span): array
    {
        return [
            'heure_debut' => substr($start, 0, 5),
            'heure_fin'   => substr($end, 0, 5),
            'dates'       => [[
                'date_debut' => $date->toDateString(),
                'date_fin'   => $date->copy()->addDays($span)->toDateString(),
            ]],
        ];
    }

    /** Lendemain du dernier créneau futur saisi par le guide, sinon aujourd'hui. */
    private function resumeDate(GuideExperience $experience): Carbon
    {
        $last = ExperiencePlannings::where('experience_id', $experience->id)
            ->where('is_auto', false)
            ->where('start_date', '>=', Carbon::today()->toDateString())
            ->whereHas('schedules')
            ->max('start_date');

        return $last ? Carbon::parse($last)->addDay()->startOfDay() : Carbon::today();
    }

    // ───────────────────────────── Génération (identique à l'API) ─────────────────────────────

    /** Recalcule les créneaux auto futurs (rythme changé). */
    public function resetAutoSlots(GuideExperience $experience): void
    {
        $this->deleteFreeSlots($experience, Carbon::today(), onlyAuto: true);
        $this->generate($experience);
    }

    /**
     * Crée les créneaux auto manquants jusqu'à aujourd'hui + 12 mois.
     *
     * @return int nombre de créneaux (horaires) créés
     */
    public function generate(GuideExperience $experience, ?Carbon $today = null): int
    {
        $wanted = $this->plan($experience, $today);
        if (empty($wanted)) {
            return 0;
        }

        $from     = Carbon::parse(array_key_first($wanted));
        $existing = $this->futurePlannings($experience, $from)->keyBy('start_date');

        $created = 0;
        foreach ($wanted as $date => $slots) {
            $planning   = $existing->get($date);
            $startTimes = $planning ? $planning->schedules->pluck('start_time')->flip() : collect();

            foreach ($slots as [$start, $end, $span]) {
                if ($startTimes->has($start)) {
                    continue;
                }
                $created++;
                $planning ??= ExperiencePlannings::create([
                    'experience_id' => $experience->id,
                    'start_date'    => $date,
                    'end_date'      => Carbon::parse($date)->addDays($span)->toDateString(), // plusieurs jours : fin = départ + durée
                    'is_auto'       => true,
                ]);
                ExperienceSchedules::create(['planning_id' => $planning->id, 'start_time' => $start, 'end_time' => $end]);
                $startTimes->put($start, true);
            }
        }

        if ($created > 0) {
            $experience->touch(); // invalide les caches de l'API basés sur updated_at
        }

        return $created;
    }

    /**
     * Créneaux voulus par la règle, de l'ancre (ou aujourd'hui) à aujourd'hui + 12 mois.
     *
     * @return array<string, array<int, array{0:string,1:string,2:int}>> date de départ => [heure début, heure fin, jours]
     */
    private function plan(GuideExperience $experience, ?Carbon $today = null): array
    {
        $mode = $experience->renewal_mode ?? self::MODE_NONE;
        if ($mode === self::MODE_NONE || ! in_array($mode, self::MODES, true)) {
            return [];
        }

        $seasonMonths = array_map('intval', (array) ($experience->season_months ?? []));
        if ($mode === self::MODE_SEASONAL && empty($seasonMonths)) {
            return [];
        }

        $rule = $this->rule($experience);
        if (! $rule['anchor']) {
            return [];
        }

        $today = ($today ?? Carbon::today())->copy()->startOfDay();
        $from  = Carbon::parse($rule['anchor'])->addDay()->max($today);
        $to    = $today->copy()->addMonths(self::WINDOW_MONTHS);

        $wanted = [];

        if ($mode === self::MODE_YEARLY) {
            foreach ($rule['yearly'] as [$monthDay, $start, $end, $span]) {
                for ($year = $from->year; $year <= $to->year; $year++) {
                    [$m, $d] = array_map('intval', explode('-', $monthDay));
                    if (! checkdate($m, $d, $year)) {
                        continue; // 29 février
                    }
                    $date = Carbon::create($year, $m, $d);
                    if ($date->betweenIncluded($from, $to)) {
                        $wanted[$date->toDateString()][] = [$start, $end, $span];
                    }
                }
            }
            ksort($wanted);
        } else {
            $byDay = collect($rule['weekly'])->groupBy(fn ($r) => $r[0]);
            for ($date = $from->copy(); $date->lte($to); $date->addDay()) {
                if (! $byDay->has($date->dayOfWeek)) {
                    continue;
                }
                // Saisonnier : c'est la date de départ qui doit être dans la saison (la fin peut déborder).
                if ($mode === self::MODE_SEASONAL && ! in_array($date->month, $seasonMonths, true)) {
                    continue;
                }
                foreach ($byDay[$date->dayOfWeek] as [, $start, $end, $span]) {
                    $wanted[$date->toDateString()][] = [$start, $end, $span];
                }
            }
        }

        return $wanted;
    }

    /**
     * Règle déduite de la saisie du guide ; anchor = dernière date (de départ) saisie.
     *
     * @return array{anchor: ?string, weekly: array<int, array{0:int,1:string,2:string,3:int}>, yearly: array<int, array{0:string,1:string,2:string,3:int}>}
     */
    public function rule(GuideExperience $experience): array
    {
        $slots = $this->ruleSlots($experience);

        if ($slots->isEmpty()) {
            return ['anchor' => null, 'weekly' => [], 'yearly' => []];
        }

        $anchor  = Carbon::parse($slots->max(fn ($s) => $s[0]));
        $isPlage = $experience->planning_type === 'hebdomadaire';

        $weeklyFrom = $anchor->copy()->subDays($isPlage ? self::PLAGE_RULE_DAYS : 364);
        $yearlyFrom = $anchor->copy()->subDays(364);

        $weekly = [];
        $yearly = [];
        foreach ($slots as [$day, $dayEnd, $start, $end]) {
            $date = Carbon::parse($day);
            $span = $date->diffInDays(Carbon::parse($dayEnd));
            if ($date->gte($weeklyFrom)) {
                $weekly["{$date->dayOfWeek}|{$start}"] = [$date->dayOfWeek, $start, $end, $span];
            }
            if ($date->gte($yearlyFrom)) {
                $yearly[$date->format('m-d') . "|{$start}"] = [$date->format('m-d'), $start, $end, $span];
            }
        }

        ksort($weekly);
        ksort($yearly);

        return ['anchor' => $anchor->toDateString(), 'weekly' => array_values($weekly), 'yearly' => array_values($yearly)];
    }

    /**
     * Créneaux qui servent de base à la règle : la dernière saisie du guide (planning_horaires),
     * sinon les créneaux saisis en base (is_auto = false).
     *
     * @return Collection<int, array{0:string,1:string,2:string,3:string}>
     */
    private function ruleSlots(GuideExperience $experience): Collection
    {
        return collect(
            ! empty($experience->planning_horaires)
                ? $this->expandHoraires($experience, $experience->planning_horaires)
                : ExperiencePlannings::with('schedules')
                    ->where('experience_id', $experience->id)
                    ->where('is_auto', false)
                    ->get()
                    ->flatMap(fn ($p) => $p->schedules->map(fn ($s) => [
                        Carbon::parse($p->start_date)->toDateString(),
                        Carbon::parse($p->end_date)->toDateString(),
                        $this->time($s->start_time),
                        $this->time($s->end_time),
                    ]))
                    ->all()
        )->filter(fn ($s) => Carbon::parse($s[0])->diffInDays(Carbon::parse($s[1])) <= self::MAX_SPAN_DAYS);
    }

    /**
     * Transforme le JSON `horaires` en créneaux [date début, date fin, heure début, heure fin].
     *
     * @return array<int, array{0:string,1:string,2:string,3:string}>
     */
    public function expandHoraires(GuideExperience $experience, array $horaires): array
    {
        $durationHours = self::hoursFromDuree($experience->duree);
        $isDayBased    = $durationHours > 0 && $durationHours < 48;
        $slots         = [];

        foreach ($horaires as $horaire) {
            if (empty($horaire['heure_debut']) || empty($horaire['heure_fin'])) {
                continue;
            }
            $hasJourCode = isset($horaire['jour_code']) && $horaire['jour_code'] !== null && $horaire['jour_code'] !== '';

            $startTime = $this->time($horaire['heure_debut']);
            $endTime   = $this->time($horaire['heure_fin']);

            if ($isDayBased && $startTime === $endTime) {
                $endTime = Carbon::createFromTimeString($startTime)
                    ->addMinutes((int) round($durationHours * 60))
                    ->format('H:i:s');
            }

            foreach ($horaire['dates'] ?? [] as $date) {
                $debut = Carbon::parse($date['date_debut']);
                $fin   = Carbon::parse($date['date_fin'] ?? $date['date_debut']);

                if ($isDayBased && $hasJourCode) {
                    $current = $debut->copy();
                    while ($current->dayOfWeek !== (int) $horaire['jour_code'] && $current->lte($fin)) {
                        $current->addDay();
                    }
                    for (; $current->lte($fin); $current->addWeek()) {
                        $slots[] = [$current->toDateString(), $current->toDateString(), $startTime, $endTime];
                    }
                } else {
                    $slots[] = [$debut->toDateString(), $fin->toDateString(), $startTime, $endTime];
                }
            }
        }

        return $slots;
    }

    /**
     * Supprime les horaires sans réservation active à partir de $from, puis les journées
     * qui n'ont plus d'horaire. Les créneaux réservés restent.
     */
    public function deleteFreeSlots(GuideExperience $experience, Carbon $from, ?Carbon $until = null, bool $onlyAuto = false): void
    {
        $plannings = ExperiencePlannings::with('schedules')
            ->where('experience_id', $experience->id)
            ->where('start_date', '>=', $from->toDateString())
            ->when($until, fn ($q) => $q->where('start_date', '<=', $until->toDateString()))
            ->when($onlyAuto, fn ($q) => $q->where('is_auto', true))
            ->get();

        if ($plannings->isEmpty()) {
            return;
        }

        $reserved = Reservation::where('experience_id', $experience->id)
            ->where('date_time', '>=', $from->toDateString())
            ->whereNotIn('status', array_map(fn ($s) => $s->value, self::FREE_STATUSES))
            ->pluck('date_time')
            ->map(fn ($dt) => Carbon::parse($dt)->format('Y-m-d H:i:s'))
            ->flip();

        foreach ($plannings as $planning) {
            $date = Carbon::parse($planning->start_date)->toDateString();
            $free = $planning->schedules->reject(fn ($s) => $reserved->has($date . ' ' . $this->time($s->start_time)));

            if ($free->count() === $planning->schedules->count()) {
                ExperienceSchedules::where('planning_id', $planning->id)->delete();
                $planning->delete();
            } elseif ($free->isNotEmpty()) {
                ExperienceSchedules::whereIn('id', $free->pluck('id'))->delete();
            }
        }
    }

    private function futurePlannings(GuideExperience $experience, ?Carbon $from = null): Collection
    {
        return ExperiencePlannings::with('schedules')
            ->where('experience_id', $experience->id)
            ->where('start_date', '>=', ($from ?? Carbon::today())->toDateString())
            ->get()
            ->each(function ($p) {
                $p->start_date = Carbon::parse($p->start_date)->toDateString();
                $p->schedules->each(fn ($s) => $s->start_time = $this->time($s->start_time));
            });
    }

    /** "3h" → 3, "1.5h" → 1.5, "2d" → 48. */
    public static function hoursFromDuree(?string $duree): float
    {
        $duree = strtolower(trim((string) $duree));
        if ($duree === '') {
            return 0;
        }

        return str_ends_with($duree, 'd') ? (float) rtrim($duree, 'd') * 24 : (float) rtrim($duree, 'h');
    }

    private function time(string $time): string
    {
        return Carbon::createFromTimeString($time)->format('H:i:s');
    }
}
