<div>
    @if ($this->showsExportProgress())
        <livewire:data-lens.export-progress :report="$this->getOwnerRecord()" :key="'data-lens-export-progress-' . $this->getOwnerRecord()->getKey()" />
    @endif

    @include('filament-panels::resources.relation-manager')
</div>
