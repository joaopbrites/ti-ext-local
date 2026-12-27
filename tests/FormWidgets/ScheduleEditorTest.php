<?php

declare(strict_types=1);

namespace Igniter\Local\Tests\FormWidgets;

use Igniter\Admin\Classes\FormField;
use Igniter\Admin\Http\Actions\FormController;
use Igniter\Local\FormWidgets\ScheduleEditor;
use Igniter\Local\Http\Controllers\Locations;
use Igniter\Local\Http\Requests\WorkingHourRequest;
use Igniter\Local\Models\Location;
use Igniter\System\Facades\Assets;

beforeEach(function(): void {
    $this->location = Location::factory()->create();

    $this->controller = resolve(Locations::class);
    $this->controller->asExtension(FormController::class)->initForm($this->location);

    $formField = (new FormField('test_field', 'Schedule editor'))->displayAs('scheduleeditor');
    $this->scheduleEditorWidget = new ScheduleEditor($this->controller, $formField, [
        'model' => $this->location,
    ]);
});

it('initializes correctly', function(): void {
    $this->scheduleEditorWidget->initialize();

    expect($this->scheduleEditorWidget->popupSize)->toBe('modal-lg')
        ->and($this->scheduleEditorWidget->formTitle)->toBe('igniter.local::default.text_title_schedule');
});

it('prepares variables correctly', function(): void {
    $this->scheduleEditorWidget->prepareVars();

    expect($this->scheduleEditorWidget->vars['field'])->toBeInstanceOf(FormField::class)
        ->and($this->scheduleEditorWidget->vars['schedules'])->toBeArray();

    // test coverage for cached schedules

    $this->scheduleEditorWidget->prepareVars();
});

it('loads assets correctly', function(): void {
    Assets::shouldReceive('addJs')->once()->with('vendor/timesheet/timesheet.js', 'timesheet-js');
    Assets::shouldReceive('addJs')->once()->with('formwidgets/recordeditor.modal.js', 'recordeditor-modal-js');
    Assets::shouldReceive('addJs')->once()->with('scheduleeditor.js', 'scheduleeditor-js');

    Assets::shouldReceive('addCss')->once()->with('vendor/timesheet/timesheet.css', 'timesheet-css');
    Assets::shouldReceive('addCss')->once()->with('scheduleeditor.css', 'scheduleeditor-css');

    $this->scheduleEditorWidget->assetPath = [];

    $this->scheduleEditorWidget->loadAssets();
});

it('loads record correctly', function(): void {
    request()->merge(['recordId' => Location::OPENING]);
    expect($this->scheduleEditorWidget->onLoadRecord())->toBeString();
});

it('saves record correctly', function(): void {
    request()->merge(['recordId' => Location::OPENING]);
    expect($this->scheduleEditorWidget->onSaveRecord())->toBeArray();
});

function makeProductionScheduleEditor(Location $location): ScheduleEditor
{
    $controller = resolve(Locations::class);
    $controller->asExtension(FormController::class)->initForm($location);

    $formField = (new FormField('test_field', 'Schedule editor'))->displayAs('scheduleeditor');
    $formField->arrayName = 'test_field';

    $widget = new ScheduleEditor($controller, $formField, [
        'model' => $location,
        'form' => 'workinghour',
        'request' => WorkingHourRequest::class,
    ]);
    $widget->initialize();

    return $widget;
}

function postScheduleData(string $scheduleCode, array $scheduleData): void
{
    $data = [
        'recordId' => $scheduleCode,
        'test_field' => ['scheduleData' => $scheduleData],
    ];

    // Simulate a form-encoded POST: populate both the request and JSON input bags.
    request()->request->add($data);
    request()->merge($data);
}

it('applies the schedule to all working types when apply to all is checked', function(): void {
    $location = Location::factory()->create();
    $widget = makeProductionScheduleEditor($location);

    postScheduleData(Location::DELIVERY, [
        'type' => 'daily',
        'days' => [1, 2, 3],
        'open' => '09:00',
        'close' => '17:00',
        'apply_to_all' => 1,
    ]);

    $response = $widget->onSaveRecord();

    foreach ([Location::OPENING, Location::DELIVERY, Location::COLLECTION] as $type) {
        $hours = $location->working_hours()->where('type', $type)->whereIsEnabled()->orderBy('weekday')->get();

        expect($hours)->toHaveCount(3)
            ->and($hours->pluck('weekday')->all())->toBe([1, 2, 3])
            ->and($hours->map(fn($hour) => $hour->getOpen())->unique()->values()->all())->toBe(['09:00'])
            ->and($hours->map(fn($hour) => $hour->getClose())->unique()->values()->all())->toBe(['17:00']);

        expect($location->workingHourType($type))->toBe('daily');
    }

    expect($response['#notification'])
        ->toContain(lang('igniter.local::default.alert_schedule_applied_to_all'));
});

it('keeps the other working types untouched when apply to all is not checked', function(): void {
    $location = Location::factory()->create();
    $widget = makeProductionScheduleEditor($location);

    $location->updateSchedule(Location::OPENING, [
        'type' => 'daily',
        'days' => [1],
        'open' => '08:00',
        'close' => '12:00',
    ]);
    $location->updateSchedule(Location::COLLECTION, [
        'type' => 'daily',
        'days' => [2],
        'open' => '10:00',
        'close' => '14:00',
    ]);

    $location->reloadRelations('working_hours');

    postScheduleData(Location::DELIVERY, [
        'type' => 'daily',
        'days' => [3],
        'open' => '09:00',
        'close' => '17:00',
        'apply_to_all' => 0,
    ]);

    $widget->onSaveRecord();

    $deliveryHours = $location->working_hours()->where('type', Location::DELIVERY)->whereIsEnabled()->get();
    expect($deliveryHours)->toHaveCount(1)
        ->and($deliveryHours->first()->weekday)->toBe(3)
        ->and($deliveryHours->first()->getOpen())->toBe('09:00')
        ->and($deliveryHours->first()->getClose())->toBe('17:00');

    $openingHours = $location->working_hours()->where('type', Location::OPENING)->whereIsEnabled()->get();
    expect($openingHours)->toHaveCount(1)
        ->and($openingHours->first()->weekday)->toBe(1)
        ->and($openingHours->first()->getOpen())->toBe('08:00')
        ->and($openingHours->first()->getClose())->toBe('12:00');

    $collectionHours = $location->working_hours()->where('type', Location::COLLECTION)->whereIsEnabled()->get();
    expect($collectionHours)->toHaveCount(1)
        ->and($collectionHours->first()->weekday)->toBe(2)
        ->and($collectionHours->first()->getOpen())->toBe('10:00')
        ->and($collectionHours->first()->getClose())->toBe('14:00');
});

it('shows the apply to all checkbox with the other working types in the label', function(): void {
    $location = Location::factory()->create();
    $widget = makeProductionScheduleEditor($location);

    request()->merge(['recordId' => Location::DELIVERY]);

    $html = $widget->onLoadRecord();

    expect($html)->toContain('name="test_field[scheduleData][apply_to_all]"')
        ->and($html)->toContain('Opening')
        ->and($html)->toContain('Pick-up');
});
