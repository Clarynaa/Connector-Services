<form method="post" action="{{ route('connectors.force', $server) }}" class="d-inline-block mb-1">
    @csrf
    <button class="btn btn-outline-primary"><i class="fas fa-sync-alt mr-1"></i>{{ __('connectors::migration.force') }}</button>
</form>
