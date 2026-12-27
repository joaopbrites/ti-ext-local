<?php

declare(strict_types=1);

namespace Igniter\Local\FormWidgets;

use Igniter\Admin\Classes\BaseFormWidget;
use Igniter\Admin\Traits\ValidatesForm;
use Igniter\Admin\Widgets\Form;
use Igniter\Cart\Classes\OrderTypes;
use Igniter\Flame\Database\Model;
use Igniter\Flame\Exception\FlashException;
use Igniter\Local\Models\Location;
use Igniter\Local\Models\WorkingHour;
use Illuminate\Support\Facades\DB;
use Override;

class ScheduleEditor extends BaseFormWidget
{
    use ValidatesForm;

    /**
     * @var Location Form model object.
     */
    public ?Model $model = null;

    public $form;

    public $popupSize = 'modal-lg';

    public $formTitle = 'igniter.local::default.text_title_schedule';

    protected $availableSchedules = [
        Location::OPENING,
        Location::DELIVERY,
        Location::COLLECTION,
    ];

    protected $schedulesCache;

    #[Override]
    public function initialize(): void
    {
        $this->fillFromConfig([
            'form',
            'popupSize',
            'formTitle',
        ]);
    }

    #[Override]
    public function render(): string
    {
        $this->prepareVars();

        return $this->makePartial('scheduleeditor/scheduleeditor');
    }

    public function prepareVars(): void
    {
        $this->model->getWorkingHours();

        $this->vars['field'] = $this->formField;
        $this->vars['schedules'] = $this->listSchedules();
    }

    #[Override]
    public function loadAssets(): void
    {
        $this->addJs('vendor/timesheet/timesheet.js', 'timesheet-js');
        $this->addJs('formwidgets/recordeditor.modal.js', 'recordeditor-modal-js');
        $this->addJs('scheduleeditor.js', 'scheduleeditor-js');

        $this->addCss('vendor/timesheet/timesheet.css', 'timesheet-css');
        $this->addCss('scheduleeditor.css', 'scheduleeditor-css');
    }

    public function onLoadRecord(): string
    {
        throw_unless($scheduleCode = input('recordId'),
            new FlashException(lang('igniter.local::default.alert_schedule_not_found')),
        );

        $scheduleItem = $this->getSchedule($scheduleCode);

        $formTitle = sprintf(lang($this->formTitle), lang($scheduleItem->name));

        return $this->makePartial('recordeditor/form', [
            'formRecordId' => $scheduleCode,
            'formTitle' => $formTitle,
            'formWidget' => $this->makeScheduleFormWidget($scheduleItem, $scheduleCode),
        ]);
    }

    public function onSaveRecord(): array
    {
        throw_unless($scheduleCode = input('recordId'),
            new FlashException(lang('igniter.local::default.alert_schedule_not_found')),
        );

        $scheduleItem = $this->getSchedule($scheduleCode);

        $form = $this->makeScheduleFormWidget($scheduleItem, $scheduleCode);

        $formData = $form->getSaveData();
        $applyToAll = (bool)array_pull($formData, 'apply_to_all', false);
        $saveData = $this->validateFormWidget($form, $formData);

        $scheduleTypes = $applyToAll ? $this->availableSchedules : [$scheduleCode];

        DB::transaction(function() use ($scheduleTypes, $saveData): void {
            $this->model->updateSchedules($scheduleTypes, $saveData);

            $this->model->reloadRelations('working_hours');

            // Check overlaps
            foreach ($scheduleTypes as $scheduleType) {
                $this->model->newWorkingSchedule($scheduleType);
            }
        });

        if ($applyToAll) {
            flash()->success(lang('igniter.local::default.alert_schedule_applied_to_all'))->now();
        } else {
            $formName = sprintf('%s %s', $scheduleCode, lang('igniter.local::default.text_schedule'));
            flash()->success(sprintf(lang('igniter::admin.alert_success'), ucfirst($formName).' '.'updated'))->now();
        }

        $this->model->reloadRelations();
        $this->schedulesCache = null;

        $this->prepareVars();

        return [
            '#notification' => $this->makePartial('flash'),
            '#'.$this->getId('schedules') => $this->makePartial('scheduleeditor/schedules'),
        ];
    }

    protected function getSchedule($scheduleCode)
    {
        throw_unless($schedule = array_get($this->listSchedules(), $scheduleCode),
            new FlashException(lang('igniter.local::default.alert_schedule_not_loaded')),
        );

        return $schedule;
    }

    protected function listSchedules()
    {
        if ($this->schedulesCache) {
            return $this->schedulesCache;
        }

        $schedules = collect(resolve(OrderTypes::class)->listOrderTypes())
            ->prepend(['name' => 'igniter::admin.text_opening'], Location::OPENING)
            ->mapWithKeys(function($definition, $code): array {
                $scheduleItem = $this->model->createScheduleItem($code);
                $scheduleItem->name = array_get($definition, 'name');

                return [$code => $scheduleItem];
            })
            ->all();

        return $this->schedulesCache = $schedules;
    }

    protected function makeScheduleFormWidget($scheduleItem, string $scheduleCode)
    {
        $widgetConfig = is_string($this->form) ? $this->loadConfig($this->form, ['form'], 'form') : $this->form;

        if (isset($widgetConfig['fields']['apply_to_all'])) {
            $widgetConfig['fields']['apply_to_all']['label'] = $this->getApplyToAllLabel($scheduleCode);
        }

        $widgetConfig['model'] = new WorkingHour;
        $widgetConfig['data'] = $scheduleItem;
        $widgetConfig['alias'] = $this->alias.'FormScheduleEditor';
        $widgetConfig['arrayName'] = $this->formField->arrayName.'[scheduleData]';
        $widgetConfig['context'] = 'edit';
        $widget = $this->makeWidget(Form::class, $widgetConfig);

        $widget->bindToController();

        $widget->previewMode = $this->previewMode;

        return $widget;
    }

    protected function getApplyToAllLabel(string $scheduleCode): string
    {
        $otherTypes = array_diff($this->availableSchedules, [$scheduleCode]);
        $otherNames = array_map(
            fn(string $type): string => lang('igniter.local::default.text_'.$type),
            $otherTypes,
        );

        return sprintf(
            lang('igniter.local::default.label_apply_to_all_schedules'),
            implode(' '.lang('igniter.local::default.text_and').' ', $otherNames),
        );
    }
}
