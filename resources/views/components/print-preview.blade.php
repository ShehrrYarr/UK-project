{{-- Place inside x-data="printPreview", then call show('receipt', data). --}}
<div wire:ignore>
    <x-ui.modal id="print-preview" title="Print preview">
        <iframe x-ref="paper" x-bind:srcdoc="html" class="w-100 border rounded bg-white" style="height: 60vh" title="Print preview"></iframe>
        <x-slot:footer>
            <button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button>
            <button type="button" class="btn btn-primary" x-on:click="print()"><i class="ri-printer-line me-1"></i>Print</button>
        </x-slot:footer>
    </x-ui.modal>
</div>
