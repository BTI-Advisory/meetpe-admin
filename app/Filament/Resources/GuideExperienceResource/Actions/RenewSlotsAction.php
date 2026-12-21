<?php

namespace App\Filament\Resources\GuideExperienceResource\Actions;

use App\Enums\GuideExperienceStatusEnum;
use App\Models\GuideExperience;
use App\Services\PlanningRenewalService;
use Filament\Actions\MountableAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;

/**
 * Action « Renouveler les créneaux » (fiche expérience et liste) : l'admin choisit le rythme
 * comme le guide dans l'app, à partir de ce que le guide faisait avant (créneaux passés).
 * Une expérience à la fois, à la demande : aucun traitement de masse.
 */
class RenewSlotsAction
{
    /** Statuts pour lesquels le renouvellement n'a pas de sens (ignorés aussi par le job de l'API). */
    private const EXCLUDED_STATUSES = [
        GuideExperienceStatusEnum::DELETED,
        GuideExperienceStatusEnum::REFUSED,
        GuideExperienceStatusEnum::ARCHIVED,
    ];

    /** @var array<int, array> détection mise en mémoire le temps de la requête */
    private static array $detected = [];

    public static function configure(MountableAction $action): MountableAction
    {
        return $action
            ->label('Renouveler les créneaux')
            ->icon('heroicon-o-arrow-path')
            ->color('info')
            ->modalHeading('Renouvellement automatique des créneaux')
            ->modalDescription('Les créneaux sont créés sur les 12 prochains mois, puis prolongés chaque nuit. Les créneaux réservés ne sont jamais supprimés.')
            ->modalSubmitActionLabel('Enregistrer et créer les créneaux')
            ->modalWidth('3xl')
            ->visible(fn (GuideExperience $record) => ! in_array(
                self::rawStatus($record),
                array_map(fn ($s) => $s->value, self::EXCLUDED_STATUSES),
                true
            ))
            ->fillForm(fn (GuideExperience $record) => self::defaults($record))
            ->form(fn (GuideExperience $record) => self::schema($record))
            ->action(function (GuideExperience $record, array $data) {
                $service  = app(PlanningRenewalService::class);
                $mode     = $data['renewal_mode'];
                $horaires = self::horaires($record, $data);

                if ($mode !== PlanningRenewalService::MODE_NONE && empty($horaires)) {
                    Notification::make()
                        ->title('Aucun jour ni horaire choisi : rien n\'a été enregistré.')
                        ->danger()
                        ->send();
                    return;
                }

                $result = $service->apply(
                    $record,
                    $mode,
                    $data['season_months'] ?? [],
                    $horaires,
                    (bool) ($data['put_online'] ?? false)
                );
                self::$detected = [];

                $body = $result['created'] . ' créneau(x) créé(s), ' . $result['future_days'] . ' date(s) à venir.';
                if (($data['put_online'] ?? false) && ! $result['online']) {
                    $body .= ' L\'expérience reste hors ligne : aucune date à venir.';
                }

                Notification::make()
                    ->title($mode === PlanningRenewalService::MODE_NONE ? 'Renouvellement désactivé' : 'Rythme enregistré')
                    ->body($body . ($result['online'] ? ' Expérience en ligne.' : ''))
                    ->success()
                    ->send();
            });
    }

    private static function schema(GuideExperience $record): array
    {
        $detected  = self::detect($record);
        $isWeekly  = fn (Get $get) => in_array($get('renewal_mode'), [PlanningRenewalService::MODE_CONTINUOUS, PlanningRenewalService::MODE_SEASONAL], true);
        $isYearly  = fn (Get $get) => $get('renewal_mode') === PlanningRenewalService::MODE_YEARLY;
        $withCount = fn (array $items) => array_map(
            fn ($i) => $i['label'] . ($i['count'] > 1 ? ' — ' . $i['count'] . ' fois' : ''),
            $items
        );

        return [
            Placeholder::make('historique')
                ->label('Ce que faisait le guide')
                ->content(self::historyHtml($record, $detected)),

            Radio::make('renewal_mode')
                ->label('Rythme')
                ->options(PlanningRenewalService::MODE_LABELS)
                ->required()
                ->live(),

            CheckboxList::make('season_months')
                ->label('Mois de la saison')
                ->options(PlanningRenewalService::MONTHS)
                ->columns(4)
                ->visible(fn (Get $get) => $get('renewal_mode') === PlanningRenewalService::MODE_SEASONAL)
                ->required(fn (Get $get) => $get('renewal_mode') === PlanningRenewalService::MODE_SEASONAL)
                ->live(),

            CheckboxList::make('weekly')
                ->label('Jours et horaires à répéter chaque semaine')
                ->helperText('Repris des créneaux du guide sur sa dernière année. Décochez ce qui était exceptionnel.')
                ->options($withCount($detected['weekly']))
                ->columns(2)
                ->bulkToggleable()
                ->visible(fn (Get $get) => $isWeekly($get) && ! empty($detected['weekly']))
                ->live(),

            Repeater::make('extra_weekly')
                ->label(empty($detected['weekly']) ? 'Jours et horaires à répéter chaque semaine' : 'Ajouter un jour / horaire')
                ->schema([
                    Select::make('jour')->label('Jour')->options(PlanningRenewalService::DAYS)->required(),
                    TimePicker::make('heure_debut')->label('Début')->seconds(false)->required(),
                    TimePicker::make('heure_fin')->label('Fin')->seconds(false)->required(),
                ])
                ->columns(3)
                ->defaultItems(0)
                ->addActionLabel('Ajouter un jour')
                ->visible($isWeekly)
                ->live(),

            CheckboxList::make('yearly')
                ->label('Dates à répéter chaque année')
                ->helperText('Dates du guide sur sa dernière année.')
                ->options($withCount($detected['yearly']))
                ->columns(3)
                ->bulkToggleable()
                ->searchable()
                ->visible($isYearly)
                ->required($isYearly)
                ->live(),

            Placeholder::make('apercu')
                ->label('Aperçu')
                ->content(fn (Get $get) => self::previewHtml($record, $get)),

            Toggle::make('put_online')
                ->label('Remettre l\'expérience en ligne s\'il y a des dates à venir')
                ->visible(self::rawStatus($record) !== GuideExperienceStatusEnum::ONLINE->value),
        ];
    }

    private static function defaults(GuideExperience $record): array
    {
        $detected = self::detect($record);
        $current  = $record->renewal_mode ?: PlanningRenewalService::MODE_NONE;
        $mode     = $current !== PlanningRenewalService::MODE_NONE ? $current : $detected['suggested_mode'];

        return [
            'renewal_mode'  => $mode,
            'season_months' => $record->season_months ?: $detected['suggested_months'],
            'weekly'        => $detected['suggested_weekly'],
            'yearly'        => $detected['suggested_yearly'],
            'extra_weekly'  => [],
            'put_online'    => self::rawStatus($record) === GuideExperienceStatusEnum::OFFLINE->value,
        ];
    }

    private static function horaires(GuideExperience $record, array $data): array
    {
        $mode = $data['renewal_mode'] ?? PlanningRenewalService::MODE_NONE;
        if ($mode === PlanningRenewalService::MODE_NONE) {
            return [];
        }

        $isYearly = $mode === PlanningRenewalService::MODE_YEARLY;

        return app(PlanningRenewalService::class)->horairesFromSelection(
            $record,
            $mode,
            $isYearly ? [] : array_values((array) ($data['weekly'] ?? [])),
            $isYearly ? array_values((array) ($data['yearly'] ?? [])) : [],
            $isYearly ? [] : array_values((array) ($data['extra_weekly'] ?? [])),
        );
    }

    private static function historyHtml(GuideExperience $record, array $detected): HtmlString
    {
        if (! $detected['anchor']) {
            return new HtmlString('Aucun créneau saisi par le guide. Ajoutez les jours et horaires à la main.');
        }

        $suggested = PlanningRenewalService::MODE_LABELS[$detected['suggested_mode']] ?? '—';
        $months    = $detected['suggested_months']
            ? ' (' . implode(', ', array_map(fn ($m) => PlanningRenewalService::MONTHS[$m], $detected['suggested_months'])) . ')'
            : '';
        $current   = $record->renewal_mode && $record->renewal_mode !== PlanningRenewalService::MODE_NONE
            ? '<br>Rythme actuel : <b>' . e(PlanningRenewalService::MODE_LABELS[$record->renewal_mode] ?? $record->renewal_mode) . '</b>'
            : '';

        return new HtmlString(
            e($detected['past_slots']) . ' créneau(x) saisi(s), dernier le <b>' . Carbon::parse($detected['anchor'])->format('d/m/Y') . '</b> · durée ' . e($record->duree) .
            '<br>Rythme proposé : <b>' . e($suggested . $months) . '</b>' . $current
        );
    }

    private static function previewHtml(GuideExperience $record, Get $get): HtmlString
    {
        $mode = $get('renewal_mode') ?? PlanningRenewalService::MODE_NONE;
        if ($mode === PlanningRenewalService::MODE_NONE) {
            return new HtmlString('Aucun créneau ne sera créé. Les créneaux automatiques à venir non réservés seront supprimés.');
        }

        $data = [
            'renewal_mode' => $mode,
            'weekly'       => $get('weekly') ?? [],
            'yearly'       => $get('yearly') ?? [],
            'extra_weekly' => $get('extra_weekly') ?? [], // lignes incomplètes ignorées par le service
        ];
        $horaires = self::horaires($record, $data);
        if (empty($horaires)) {
            return new HtmlString('<span style="color:#b45309">Choisissez au moins un jour / horaire.</span>');
        }

        $plan = app(PlanningRenewalService::class)->preview($record, $mode, (array) ($get('season_months') ?? []), $horaires);
        if (empty($plan)) {
            return new HtmlString('<span style="color:#b45309">Aucun nouveau créneau dans les 12 prochains mois avec ce choix.</span>');
        }

        $dates  = array_keys($plan);
        $slots  = array_sum(array_map('count', $plan));
        $months = collect($dates)
            ->groupBy(fn ($d) => substr($d, 0, 7))
            ->map(fn ($ds, $ym) => Carbon::parse($ym . '-01')->locale('fr')->translatedFormat('M y') . ' : ' . count($ds))
            ->implode(' · ');
        $first  = collect(array_slice($dates, 0, 4))
            ->map(fn ($d) => Carbon::parse($d)->locale('fr')->translatedFormat('D d/m') . ' ' . implode(', ', array_map(fn ($s) => substr($s[0], 0, 5), $plan[$d])))
            ->implode(' · ');

        return new HtmlString(
            '<b>' . $slots . ' créneau(x)</b> sur <b>' . count($dates) . ' date(s)</b>, du ' .
            Carbon::parse($dates[0])->format('d/m/Y') . ' au ' . Carbon::parse(end($dates))->format('d/m/Y') .
            '<br>Prochains : ' . e($first) .
            '<br><span style="font-size:12px;color:#6b7280">' . e($months) . '</span>'
        );
    }

    private static function detect(GuideExperience $record): array
    {
        return self::$detected[$record->id] ??= app(PlanningRenewalService::class)->detect($record);
    }

    private static function rawStatus(GuideExperience $record): ?string
    {
        return $record->getRawOriginal('status');
    }
}
