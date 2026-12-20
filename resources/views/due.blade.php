@if(!$due)
    <span class="badge badge-secondary">{{ __('connectors::migration.held') }}</span>
@elseif($due <= now()->timestamp)
    <span class="badge badge-danger">{{ __('connectors::migration.now') }}</span>
@else
    <span class="badge badge-warning">{{ gmdate('Y-m-d H:i', $due) }} UTC · {{ \Carbon\CarbonInterval::seconds(max(1, $due - now()->timestamp))->cascade()->locale(app()->getLocale())->forHumans(['parts' => 2]) }}</span>
@endif
