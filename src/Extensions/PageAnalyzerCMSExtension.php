<?php

declare(strict_types=1);

namespace Kalakotra\PageAnalyzer\Extensions;

use SilverStripe\Core\Extension;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Forms\FieldList;
use SilverStripe\View\Requirements;
use Lekoala\CmsActions\CustomAction;

/**
 * Extends SiteTree to inject AI action buttons into the CMS toolbar.
 *
 * All action handlers live on PageAnalyzerExtension (the DataObject extension).
 * lekoala/silverstripe-cms-actions routes CustomAction clicks to DataObject methods
 * via AJAX, so no controller-level handlers are needed here.
 *
 * Buttons added:
 *  - "Analyse with AI"        → calls PageAnalyzerExtension::doAnalyseWithAI()
 *  - "Apply All AI Changes"   → calls PageAnalyzerExtension::doApplyAllAIChanges()
 *    (shown only when HasAIRecommendation is true)
 *
 * Apply via YAML:
 * ```yaml
 * SilverStripe\CMS\Model\SiteTree:
 *   extensions:
 *     - Kalakotra\PageAnalyzer\Extensions\PageAnalyzerCMSExtension
 * ```
 */
class PageAnalyzerCMSExtension extends Extension
{
    // No allowed_actions needed — all handlers are on the DataObject extension.

    // =========================================================================
    // updateCMSActions — inject buttons into CMS toolbar
    // =========================================================================

    public function updateCMSActions(FieldList $actions): void
    {
        Requirements::customCSS($this->getAdminCSS(), 'pageanalyzer-admin');

        /** @var SiteTree $page */
        $page = $this->owner;
        if (!$page->hasExtension(PageAnalyzerExtension::class)) {
            return;
        }

        $majorActions = $actions->fieldByName('MajorActions') ?? $actions;

        // ── Primary: "Analyse with AI" ────────────────────────────────────────
        // CustomAction routes the click to PageAnalyzerExtension::doAnalyseWithAI()
        // on the page DataObject via AJAX. setShouldRefresh() reloads the CMS
        // after the action completes so the AI Analysis tab shows new data.
        $analyseAction = CustomAction::create('doAnalyseWithAI', 'Analyse with AI')
            ->setShouldRefresh(true)
            ->addExtraClass('btn btn-outline-primary pageanalyzer-analyse-btn')
            ->setDescription('Generates SEO recommendations using the active AI provider.');

        $majorActions->push($analyseAction);

        // ── Secondary: apply buttons — only when recommendations exist ─────────
        /*if ($page->HasAIRecommendation) {
            $majorActions->push(
                CustomAction::create('doApplyAllAIChanges', 'Apply All AI Changes')
                    ->setShouldRefresh(true)
                    ->addExtraClass('btn btn-success pageanalyzer-apply-all-btn')
                    ->setDescription('Applies Meta Title, Meta Description and Content from AI recommendations.')
            );
        }*/
    }

    // =========================================================================
    // Inline CSS
    // =========================================================================

    private function getAdminCSS(): string
    {
        return <<<CSS
        /* ── PageAnalyzer Admin Styles ──────────────────────────────── */

        /* Indicator banner */
        .pageanalyzer-indicator-banner {
            background: #fff3cd;
            border-left: 4px solid #ffc107;
            color: #856404;
            padding: 10px 16px;
            border-radius: 4px;
            margin-bottom: 16px;
            font-size: 13px;
        }

        /* Meta info line */
        .pageanalyzer-meta {
            font-size: 12px;
            color: #6c757d;
            margin-bottom: 12px;
        }
        .pageanalyzer-meta code {
            background: #f1f3f5;
            padding: 1px 5px;
            border-radius: 3px;
        }

        /* Section title */
        .pageanalyzer-section-title {
            font-size: 14px;
            font-weight: 600;
            color: #343a40;
            margin: 20px 0 10px;
            padding-bottom: 6px;
            border-bottom: 2px solid #e9ecef;
        }

        /* Comparison table */
        .pageanalyzer-comparison-wrap { overflow-x: auto; margin-bottom: 24px; }

        .pageanalyzer-comparison-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 13px;
        }
        .pageanalyzer-comparison-table th,
        .pageanalyzer-comparison-table td {
            padding: 10px 14px;
            border: 1px solid #dee2e6;
            vertical-align: top;
        }
        .pageanalyzer-comparison-table thead th {
            background: #f8f9fa;
            font-weight: 600;
            color: #495057;
        }
        .col-label  { width: 15%; background: #f8f9fa; }
        .col-current { width: 42%; }
        .col-ai     { width: 43%; background: #f0fff4; }

        /* Value display */
        .pageanalyzer-value {
            font-size: 13px;
            color: #212529;
            margin-bottom: 6px;
            line-height: 1.5;
        }
        .pageanalyzer-value--ai { font-weight: 500; color: #0a5c2e; }

        /* Character count badge */
        .pageanalyzer-char-badge {
            display: inline-block;
            font-size: 11px;
            padding: 2px 8px;
            border-radius: 10px;
            margin-top: 4px;
            margin-bottom: 8px;
        }
        .pageanalyzer-char-badge--ok    { background: #d4edda; color: #155724; }
        .pageanalyzer-char-badge--warn  { background: #fff3cd; color: #856404; }
        .pageanalyzer-char-badge--over  { background: #f8d7da; color: #721c24; }
        .pageanalyzer-char-badge--empty { background: #e9ecef; color: #6c757d; }

        /* Empty state */
        .pageanalyzer-empty { color: #adb5bd; font-style: italic; font-size: 12px; }

        /* Content comparison — two column layout */
        .pageanalyzer-comparison-wrap--content { margin-top: 8px; }
        .pageanalyzer-content-cols {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 16px;
        }
        .pageanalyzer-content-col {
            border: 1px solid #dee2e6;
            border-radius: 4px;
            overflow: hidden;
        }
        .pageanalyzer-content-col--ai { border-color: #b7dfc5; background: #f0fff4; }
        .pageanalyzer-content-col-header {
            background: #f8f9fa;
            padding: 8px 12px;
            font-size: 12px;
            font-weight: 600;
            color: #495057;
            border-bottom: 1px solid #dee2e6;
        }
        .pageanalyzer-content-col--ai .pageanalyzer-content-col-header {
            background: #d4edda;
            border-color: #b7dfc5;
            color: #155724;
        }
        .pageanalyzer-content-preview {
            padding: 12px;
            font-size: 13px;
            line-height: 1.6;
            max-height: 320px;
            overflow-y: auto;
        }

        /* Sidebar badge */
        .pageanalyzer-sidebar-badge {
            display: block;
            padding: 4px 10px;
            border-radius: 12px;
            font-size: 11px;
            font-weight: 600;
            margin-top: 4px;
        }
        .pageanalyzer-sidebar-badge--pending {
            background: #fff3cd;
            color: #856404;
            border: 1px solid #ffc107;
        }
        .pageanalyzer-sidebar-badge--none {
            background: #f8f9fa;
            color: #6c757d;
            border: 1px solid #dee2e6;
        }

        /* Toolbar buttons */
        .pageanalyzer-analyse-btn  { margin-right: 6px; }
        CSS;
    }
}
