<?php
defined('AKEEBA') || die;

/** @var \Akeeba\Panopticon\View\J2commerceaudit\Html $this */

$badges = [
    'j2store'   => ['text-bg-danger', 'fa-circle-xmark'],
    'migrating' => ['text-bg-warning', 'fa-triangle-exclamation'],
    'outdated'  => ['text-bg-warning', 'fa-arrow-up'],
    'orphans'   => ['text-bg-secondary', 'fa-broom'],
    'current'   => ['text-bg-success', 'fa-circle-check'],
];
$none = $this->getLanguage()->text('PANOPTICON_PLG_J2COMMERCEAUDIT_NOT_INSTALLED');
$isSuper = $this->getContainer()->userManager->getUser()->getPrivilege('panopticon.super');
?>

@if ($this->latest !== null)
    <p class="lead">@sprintf('PANOPTICON_PLG_J2COMMERCEAUDIT_LATEST', $this->escape($this->latest))</p>
@else
    <div class="alert alert-warning">@lang('PANOPTICON_PLG_J2COMMERCEAUDIT_LATEST_UNKNOWN')</div>
@endif

@if (empty($this->rows))
    <div class="alert alert-info">@lang('PANOPTICON_PLG_J2COMMERCEAUDIT_NONE')</div>
@else
    <table class="table table-striped align-middle">
        <caption class="visually-hidden">@lang('PANOPTICON_PLG_J2COMMERCEAUDIT_CAPTION')</caption>
        <thead>
        <tr>
            <th scope="col">@lang('PANOPTICON_MAIN_SITES_THEAD_SITE')</th>
            <th scope="col">@lang('PANOPTICON_PLG_J2COMMERCEAUDIT_COL_STATUS')</th>
            <th scope="col">@lang('PANOPTICON_PLG_J2COMMERCEAUDIT_COL_J2C')</th>
            <th scope="col">@lang('PANOPTICON_PLG_J2COMMERCEAUDIT_COL_J2STORE')</th>
            <th scope="col" class="text-end">@lang('PANOPTICON_PLG_J2COMMERCEAUDIT_COL_J2STORE_EXT')</th>
            <th scope="col" class="text-end">@lang('PANOPTICON_PLG_J2COMMERCEAUDIT_COL_DISABLED')</th>
            <th scope="col" class="text-end">@lang('PANOPTICON_PLG_J2COMMERCEAUDIT_COL_UPDATES')</th>
        </tr>
        </thead>
        <tbody>
        @foreach ($this->rows as $row)
            <?php [$badgeClass, $icon] = $badges[$row->status]; ?>
            <tr>
                <th scope="row">
                    <a class="fw-medium" href="@route(sprintf('index.php?view=site&task=read&id=%d', $row->id))">{{{ $row->name }}}</a>
                    <div class="small text-body-secondary">{{{ $row->url }}}</div>
                    @if ($isSuper)
                        <a class="small" href="@route(sprintf('index.php?view=j2commerceaudit&task=site&id=%d', $row->id))">
                            <span class="fa fa-screwdriver-wrench" aria-hidden="true"></span>
                            @sprintf('PANOPTICON_PLG_J2COMMERCEAUDIT_MANAGE', $this->escape($row->name))
                        </a>
                    @endif
                </th>
                <td>
                    <span class="badge {{ $badgeClass }}">
                        <span class="fa {{ $icon }}" aria-hidden="true"></span>
                        @lang('PANOPTICON_PLG_J2COMMERCEAUDIT_STATUS_' . strtoupper($row->status))
                    </span>
                </td>
                <td>{{{ $row->j2c ?? $none }}}</td>
                <td>{{{ $row->j2store ?? $none }}}</td>
                @foreach (['j2storeCount', 'disabled', 'updates'] as $bucket)
                    <td class="text-end">
                        @if ($row->$bucket > 0)
                            <a href="@route(sprintf('index.php?view=j2commerceaudit&task=export&id=%d&bucket=%s', $row->id, $bucket))"
                               download
                               aria-label="{{{ $this->getLanguage()->sprintf('PANOPTICON_PLG_J2COMMERCEAUDIT_DOWNLOAD_' . strtoupper($bucket), $row->$bucket, $row->name) }}}">
                                {{{ $row->$bucket }}}
                                <span class="fa fa-file-csv ms-1" aria-hidden="true"></span>
                            </a>
                        @else
                            0
                        @endif
                    </td>
                @endforeach
            </tr>
        @endforeach
        </tbody>
    </table>
@endif

<p class="small text-body-secondary">@lang('PANOPTICON_PLG_J2COMMERCEAUDIT_DATA_NOTE')</p>
