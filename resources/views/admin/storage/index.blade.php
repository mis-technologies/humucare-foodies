@extends('admin.layouts.app')
@section('panel')

@php
    $driver    = config('filesystems.default');
    $onMarvx   = $driver === 'marvx';
    $ready     = $client->isConfigured();
@endphp

<div class="row">
    <div class="col-lg-12">
        <div class="alert alert-{{ $onMarvx ? 'success' : 'info' }}" role="alert">
            <i class="las la-database"></i>
            @lang('The storefront is currently reading files from')
            <strong>{{ $onMarvx ? __('MarvX') : ($driver === 's3' ? __('AWS S3') : __('the local disk')) }}</strong>.
            @unless ($onMarvx)
                @lang('Move the files across first, then switch the driver — switching before the files are there would break every image on the site.')
            @endunless
        </div>
    </div>

    {{-- 1. connection --}}
    <div class="col-lg-12">
        <div class="card b-radius--10 mb-4">
            <div class="card-header"><h5 class="mb-0">@lang('1. MarvX connection')</h5></div>
            <div class="card-body">
                <ul class="list-group mb-3">
                    <li class="list-group-item d-flex justify-content-between">
                        <span>@lang('API')</span>
                        <span class="fw-bold">{{ config('filesystems.disks.marvx.base_uri') ?: __('not set') }}</span>
                    </li>
                    <li class="list-group-item d-flex justify-content-between">
                        <span>@lang('Token')</span>
                        <span class="fw-bold">{{ config('filesystems.disks.marvx.token') ? __('set') : __('missing') }}</span>
                    </li>
                    <li class="list-group-item d-flex justify-content-between">
                        <span>@lang('Bucket id')</span>
                        <span class="fw-bold">{{ config('filesystems.disks.marvx.bucket') ?: __('missing') }}</span>
                    </li>
                    <li class="list-group-item d-flex justify-content-between">
                        <span>@lang('Public URL')</span>
                        <span class="fw-bold">{{ config('filesystems.disks.marvx.public_url') ?: __('missing') }}</span>
                    </li>
                </ul>

                <button class="btn btn--primary" id="testBtn" @disabled(!$ready)>
                    <i class="las la-plug"></i> @lang('Test connection')
                </button>
                <form action="{{ route('admin.storage.public') }}" method="POST" class="d-inline">
                    @csrf
                    <button class="btn btn--success" @disabled(!$ready)>
                        <i class="las la-globe"></i> @lang('Make bucket public')
                    </button>
                </form>

                @unless ($ready)
                    <p class="text-muted mt-3 mb-0">
                        <small>@lang('Set MARVX_TOKEN, MARVX_BUCKET_ID and MARVX_PUBLIC_URL in your environment, then redeploy.')</small>
                    </p>
                @endunless

                <pre id="testOut" class="mt-3 p-3 d-none"
                     style="background:#f6f6fb;border-radius:8px;max-height:280px;overflow:auto;font-size:12.5px"></pre>
            </div>
        </div>
    </div>

    {{-- 2. the move --}}
    <div class="col-lg-12">
        <div class="card b-radius--10 mb-4">
            <div class="card-header"><h5 class="mb-0">@lang('2. Move files from AWS S3 to MarvX')</h5></div>
            <div class="card-body">
                <p class="text-muted">
                    @lang('Every file is copied, never deleted from S3 — so if anything goes wrong the originals are untouched.
                    Files already on MarvX are skipped, so you can safely run this again or resume after closing the tab.')
                </p>

                <div class="form-group" style="max-width:320px">
                    <label class="form-control-label">@lang('Copy from')</label>
                    <select class="form-control" id="sourceDisk">
                        <option value="s3_public">@lang('AWS S3 — public URLs (no AWS keys needed)')</option>
                        <option value="s3">@lang('AWS S3 — API (needs AWS keys)')</option>
                        <option value="public">@lang('Local disk (public/)')</option>
                    </select>
                    <small class="text-muted d-block mt-1">
                        @lang('The public option takes the file list from this database and downloads each file
                        over the bucket\'s public address, so no AWS credentials are used. S3 refuses to list a
                        bucket publicly even when its files are public, which is why the list comes from here.')
                    </small>
                </div>

                <button class="btn btn--primary btn-lg" id="migrateBtn" @disabled(!$ready)>
                    <i class="las la-exchange-alt"></i> @lang('Move all files to MarvX')
                </button>
                <button class="btn btn--danger d-none" id="cancelBtn">@lang('Stop')</button>

                <div id="progressWrap" class="mt-4 {{ $migration && $migration->total_files ? '' : 'd-none' }}">
                    <div class="progress" style="height:22px">
                        <div class="progress-bar progress-bar-striped progress-bar-animated"
                             id="progressBar" role="progressbar"
                             style="width: {{ $migration->percent ?? 0 }}%">
                            {{ $migration->percent ?? 0 }}%
                        </div>
                    </div>
                    <p class="mt-2 mb-0" id="progressText">
                        @if ($migration)
                            {{ $migration->moved_files }} @lang('moved'),
                            {{ $migration->skipped_files }} @lang('skipped'),
                            {{ $migration->failed_files }} @lang('failed')
                            @lang('of') {{ $migration->total_files }}
                        @endif
                    </p>
                    <div id="failList" class="mt-3"></div>
                </div>
            </div>
        </div>
    </div>

    {{-- 3. switch over --}}
    <div class="col-lg-12">
        <div class="card b-radius--10">
            <div class="card-header"><h5 class="mb-0">@lang('3. Serve files from MarvX')</h5></div>
            <div class="card-body">
                @php
                    $run        = $migration;
                    $moveDone   = $run && !$run->isRunning();
                    $hasFails   = $run && $run->failed_files > 0;
                @endphp

                @if ($onMarvx)
                    <p class="text-success">
                        <i class="las la-check-circle"></i>
                        <strong>@lang('The storefront is serving files from MarvX.')</strong>
                    </p>
                    <form action="{{ route('admin.storage.switch') }}" method="POST"
                        onsubmit="return confirm('@lang('Point the storefront back at AWS S3?')')">
                        @csrf
                        <input type="hidden" name="driver" value="s3">
                        <button class="btn btn--danger">
                            <i class="las la-undo"></i> @lang('Switch back to AWS S3')
                        </button>
                    </form>
                    <p class="text-muted mt-2 mb-0">
                        <small>@lang('Files were copied, not moved, so everything is still on S3 and switching back is safe.')</small>
                    </p>
                @else
                    <p class="text-muted">
                        @lang('This takes effect immediately on every container — it is stored in the database, not in the
                        environment, so no redeploy is needed and nothing can be left half-switched.')
                    </p>

                    @unless ($moveDone)
                        <div class="alert alert-warning">
                            <i class="las la-exclamation-triangle"></i>
                            @lang('Finish step 2 first. Switching now would point the site at files that are not there yet.')
                        </div>
                    @endunless

                    <form action="{{ route('admin.storage.switch') }}" method="POST"
                        onsubmit="return confirm('@lang('Serve all images and files from MarvX from now on?')')">
                        @csrf
                        <input type="hidden" name="driver" value="marvx">

                        @if ($hasFails)
                            <div class="form-check mb-3">
                                <input class="form-check-input" type="checkbox" name="force" value="1" id="forceSwitch">
                                <label class="form-check-label" for="forceSwitch">
                                    @lang('Switch anyway — I accept that') {{ $run->failed_files }}
                                    @lang('file(s) that failed to move will be missing')
                                </label>
                            </div>
                        @endif

                        <button class="btn btn--success btn-lg" @disabled(!$ready || !$moveDone)>
                            <i class="las la-exchange-alt"></i> @lang('Serve files from MarvX')
                        </button>
                    </form>
                @endif
            </div>
        </div>
    </div>
</div>

@endsection

@push('script')
<script>
'use strict';
(function ($) {
    var testUrl   = "{{ route('admin.storage.test') }}";
    var startUrl  = "{{ route('admin.storage.start') }}";
    var batchUrl  = "{{ route('admin.storage.batch') }}";
    var cancelUrl = "{{ route('admin.storage.cancel') }}";
    var token     = "{{ csrf_token() }}";
    var migrationId = null;
    var stopped = false;

    $('#testBtn').on('click', function () {
        var $b = $(this).prop('disabled', true).html('<i class="las la-spinner la-spin"></i> Testing…');
        $.post(testUrl, { _token: token })
            .done(function (r) {
                $('#testOut').removeClass('d-none').text(JSON.stringify(r, null, 2));
                notify(r.ok ? 'success' : 'error', r.ok ? 'MarvX connection works.' : 'Connection test failed — see the detail below.');
            })
            .fail(function (x) { notify('error', 'Test request failed (' + x.status + ')'); })
            .always(function () { $b.prop('disabled', false).html('<i class="las la-plug"></i> Test connection'); });
    });

    function render(p) {
        $('#progressWrap').removeClass('d-none');
        $('#progressBar').css('width', p.percent + '%').text(p.percent + '%');
        $('#progressText').text(p.moved + ' moved, ' + p.skipped + ' skipped, ' + p.failed +
            ' failed of ' + p.total + '  (' + p.mb + ' MB)');
        if (p.failures && p.failures.length) {
            var html = '<div class="alert alert-warning mb-0"><strong>Some files did not move:</strong><ul class="mb-0 mt-2">';
            p.failures.forEach(function (f) {
                html += '<li><code>' + $('<div>').text(f.key).html() + '</code> — ' + $('<div>').text(f.error).html() + '</li>';
            });
            $('#failList').html(html + '</ul></div>');
        }
    }

    function runBatch() {
        if (stopped) { return; }
        $.post(batchUrl, { _token: token, migration_id: migrationId })
            .done(function (p) {
                render(p);
                if (!p.done) {
                    runBatch();
                } else {
                    finish(p);
                }
            })
            .fail(function (x) {
                notify('error', 'A batch failed (' + x.status + '). Progress is saved — press the button again to resume.');
                reset();
            });
    }

    function finish(p) {
        $('#progressBar').removeClass('progress-bar-animated');
        notify(p.failed > 0 ? 'warning' : 'success',
            p.failed > 0
                ? ('Finished with ' + p.failed + ' failure(s). Fix those, then run again — moved files are skipped.')
                : ('All done — ' + p.moved + ' file(s) now on MarvX. You can switch the driver.'));
        reset();
    }

    function reset() {
        $('#migrateBtn').prop('disabled', false).html('<i class="las la-exchange-alt"></i> Move all files to MarvX');
        $('#cancelBtn').addClass('d-none');
    }

    $('#migrateBtn').on('click', function () {
        var src = $('#sourceDisk option:selected').text();
        if (!confirm('Copy every file from ' + src + ' to MarvX? Nothing is deleted from the source.')) { return; }
        stopped = false;
        $(this).prop('disabled', true).html('<i class="las la-spinner la-spin"></i> Moving…');
        $('#cancelBtn').removeClass('d-none');
        $('#failList').empty();

        $.post(startUrl, { _token: token, source: $('#sourceDisk').val() })
            .done(function (r) {
                if (!r.ok) { notify('error', r.message || 'Could not start.'); reset(); return; }
                migrationId = r.migration_id;
                if (r.resumed) { notify('success', 'Resuming the previous run.'); }
                runBatch();
            })
            .fail(function (x) {
                notify('error', (x.responseJSON && x.responseJSON.message) || ('Could not start (' + x.status + ')'));
                reset();
            });
    });

    $('#cancelBtn').on('click', function () {
        stopped = true;
        $.post(cancelUrl, { _token: token, migration_id: migrationId }).always(function () {
            notify('success', 'Stopped. Progress is saved — press the button again to resume.');
            reset();
        });
    });
})(jQuery);
</script>
@endpush
