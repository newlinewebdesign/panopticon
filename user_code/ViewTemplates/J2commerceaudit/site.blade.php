<?php
defined('AKEEBA') || die;

/** @var \Akeeba\Panopticon\View\J2commerceaudit\Html $this */

$lang     = $this->getLanguage();
$siteId   = (int) $this->site->getId();
$siteName = (string) $this->site->getFieldValue('name');
$gate     = $this->backupGate;
$canAct   = $this->hasRemover && ($gate->ok || !$gate->akeeba);
?>

@if (!empty($this->results))
    <table class="table table-sm align-middle mb-4">
        <caption>@lang('PANOPTICON_PLG_J2COMMERCEAUDIT_RESULTS_CAPTION')</caption>
        <thead>
        <tr>
            <th scope="col">@lang('PANOPTICON_PLG_J2COMMERCEAUDIT_COL_EXTENSION')</th>
            <th scope="col">@lang('PANOPTICON_PLG_J2COMMERCEAUDIT_COL_RESULT')</th>
            <th scope="col">@lang('PANOPTICON_PLG_J2COMMERCEAUDIT_COL_MESSAGE')</th>
        </tr>
        </thead>
        <tbody>
        @foreach ($this->results as $r)
            <tr>
                <th scope="row">{{{ $r['name'] }}} <span class="small text-body-secondary">({{{ $r['type'] }}})</span></th>
                <td>
                    @if ($r['removed'])
                        <span class="badge text-bg-success"><span class="fa fa-check" aria-hidden="true"></span> @lang('PANOPTICON_PLG_J2COMMERCEAUDIT_RESULT_REMOVED')</span>
                    @else
                        <span class="badge text-bg-danger"><span class="fa fa-xmark" aria-hidden="true"></span> @lang('PANOPTICON_PLG_J2COMMERCEAUDIT_RESULT_FAILED')</span>
                    @endif
                </td>
                <td>{{{ $r['message'] }}}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
@endif

@if (!$this->hasRemover)
    <div class="alert alert-warning">@sprintf('PANOPTICON_PLG_J2COMMERCEAUDIT_NO_REMOVER', $this->escape($this->container->router->route('index.php?view=extensioninstall')))</div>
@endif

@if ($gate->akeeba && $gate->ok)
    <div class="alert alert-success">@sprintf('PANOPTICON_PLG_J2COMMERCEAUDIT_BACKUP_OK', $this->escape($gate->when))</div>
@elseif ($gate->akeeba)
    <div class="alert alert-danger">
        @lang($gate->error ? 'PANOPTICON_PLG_J2COMMERCEAUDIT_BACKUP_UNREADABLE' : 'PANOPTICON_PLG_J2COMMERCEAUDIT_BACKUP_MISSING')
        <a class="alert-link" href="@route(sprintf('index.php?view=site&task=read&id=%d', $siteId))">@lang('PANOPTICON_PLG_J2COMMERCEAUDIT_BACKUP_GO')</a>
    </div>
@endif

<form action="@route('index.php?view=j2commerceaudit')" method="post" name="adminForm" id="adminForm">
    @if ($canAct && !$gate->akeeba)
        <div class="alert alert-warning">
            <p class="mb-2">@lang('PANOPTICON_PLG_J2COMMERCEAUDIT_BACKUP_NO_AKEEBA')</p>
            <div class="form-check">
                <input class="form-check-input" type="checkbox" name="confirm_backup" value="1" id="confirmBackup" required>
                <label class="form-check-label fw-medium" for="confirmBackup">@lang('PANOPTICON_PLG_J2COMMERCEAUDIT_BACKUP_CONFIRM')</label>
            </div>
        </div>
    @endif

    <p>
        <a href="@route(sprintf('index.php?view=j2commerceaudit&task=site&id=%d%s', $siteId, $this->showAll ? '' : '&all=1'))">
            @lang($this->showAll ? 'PANOPTICON_PLG_J2COMMERCEAUDIT_SHOW_RELATED' : 'PANOPTICON_PLG_J2COMMERCEAUDIT_SHOW_ALL')
        </a>
    </p>

    @if (empty($this->extensions))
        <div class="alert alert-info">@lang('PANOPTICON_PLG_J2COMMERCEAUDIT_SITE_NONE')</div>
    @else
        <table class="table table-striped align-middle">
            <caption class="visually-hidden">@sprintf('PANOPTICON_PLG_J2COMMERCEAUDIT_SITE_CAPTION', $this->escape($siteName))</caption>
            <thead>
            <tr>
                <th scope="col"><span class="visually-hidden">@lang('PANOPTICON_PLG_J2COMMERCEAUDIT_COL_SELECT')</span></th>
                <th scope="col">@lang('PANOPTICON_PLG_J2COMMERCEAUDIT_COL_EXTENSION')</th>
                <th scope="col">@lang('PANOPTICON_PLG_J2COMMERCEAUDIT_COL_TYPE')</th>
                <th scope="col">@lang('PANOPTICON_PLG_J2COMMERCEAUDIT_COL_ELEMENT')</th>
                <th scope="col">@lang('PANOPTICON_PLG_J2COMMERCEAUDIT_COL_VERSION')</th>
                <th scope="col">@lang('PANOPTICON_PLG_J2COMMERCEAUDIT_COL_STATE')</th>
            </tr>
            </thead>
            <tbody>
            @foreach ($this->extensions as $e)
                <tr>
                    <td>
                        <input class="form-check-input" type="checkbox" name="eid[]" value="{{ (int) $e['id'] }}" id="eid{{ (int) $e['id'] }}"
                               {{ $canAct && !$e['locked'] ? '' : 'disabled' }}>
                        <label class="visually-hidden" for="eid{{ (int) $e['id'] }}">@sprintf('PANOPTICON_PLG_J2COMMERCEAUDIT_SELECT_ONE', $this->escape($e['name']))</label>
                    </td>
                    <th scope="row">{{{ $e['name'] }}} <span class="small text-body-secondary">#{{ (int) $e['id'] }}</span></th>
                    <td>{{{ $e['type'] }}}<span class="small text-body-secondary">{{{ $e['client'] !== '' ? ' · ' . $e['client'] : '' }}}</span></td>
                    <td><code>{{{ $e['element'] }}}</code>{{{ $e['folder'] !== '' ? ' (' . $e['folder'] . ')' : '' }}}</td>
                    <td>{{{ $e['version'] }}}</td>
                    <td>
                        @if ($e['locked'])
                            <span class="badge text-bg-secondary"><span class="fa fa-lock" aria-hidden="true"></span> @lang('PANOPTICON_PLG_J2COMMERCEAUDIT_STATE_LOCKED')</span>
                        @elseif ($e['enabled'])
                            <span class="badge text-bg-success"><span class="fa fa-check" aria-hidden="true"></span> @lang('PANOPTICON_PLG_J2COMMERCEAUDIT_STATE_ENABLED')</span>
                        @else
                            <span class="badge text-bg-warning"><span class="fa fa-pause" aria-hidden="true"></span> @lang('PANOPTICON_PLG_J2COMMERCEAUDIT_STATE_DISABLED')</span>
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif

    <input type="hidden" name="task" id="task" value="site">
    <input type="hidden" name="id" value="{{ $siteId }}">
    <input type="hidden" name="token" value="@token()">
</form>

<p class="small text-body-secondary">@lang('PANOPTICON_PLG_J2COMMERCEAUDIT_SITE_NOTE')</p>
