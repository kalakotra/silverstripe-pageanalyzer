<?php

declare(strict_types=1);

namespace Kalakotra\PageAnalyzer\Services;

use Psr\Log\LoggerInterface;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;
use Kalakotra\AIGateway\Exceptions\AIProviderException;
use Kalakotra\AIGateway\Services\AIGatewayService;
use Kalakotra\PageAnalyzer\Exceptions\PageAnalysisException;

/**
 * Analyses a SiteTree page using the AIGateway and persists SEO recommendations.
 *
 * Responsibilities:
 *  1. Build a strict JSON-only prompt from page content + focus keywords.
 *  2. Delegate the API call to AIGatewayService::ask().
 *  3. Parse, validate and sanitise the JSON response.
 *  4. Persist recommendations to AIRecommended* fields on the page.
 *
 * Usage:
 * ```php
 * $service  = PageAnalysisService::create();
 * $response = $service->analyse($page);
 * // $page->AIRecommendedMetaTitle is now populated
 * ```
 */
class PageAnalysisService
{
    use Configurable;
    use Injectable;

    /**
     * Maximum length enforced on AI-returned meta title before saving.
     * @config
     */
    private static int $meta_title_max = 60;

    /**
     * Maximum length enforced on AI-returned meta description before saving.
     * @config
     */
    private static int $meta_description_max = 160;

    /**
     * Caller context label written to AILog for every call from this service.
     * @config
     */
    private static string $caller_context = 'page-analysis';

    // =========================================================================
    // Constructor
    // =========================================================================

    public function __construct(
        private readonly AIGatewayService $gateway,
        private readonly LoggerInterface $logger,
    ) {}

    // =========================================================================
    // Public API
    // =========================================================================

    /**
     * Run a full AI analysis on $page and persist the recommendations.
     *
     * @param  SiteTree $page  Must have the PageAnalyzerExtension applied.
     * @return array{meta_title: string, meta_description: string, content: string}
     *
     * @throws PageAnalysisException  On gateway failure or unparseable AI response.
     */
    public function analyse(SiteTree $page): array
    {
        $this->assertExtensionApplied($page);

        $prompt = $this->buildPrompt($page);

        // ── 1. Call AIGateway ────────────────────────────────────────────────
        try {
            $dto = $this->gateway->ask($prompt, [
                'system'         => $this->buildSystemPrompt(),
                'temperature'    => 0.4,   // Lower temperature = more deterministic JSON output
                'max_tokens'     => 1024,
                'caller_class'   => static::class,
                'caller_context' => self::config()->get('caller_context'),
            ]);
        } catch (AIProviderException $e) {
            throw new PageAnalysisException(
                message: 'AI Gateway call failed: ' . $e->getMessage(),
                reason: 'gateway_error',
                previous: $e,
            );
        }

        // ── 2. Parse response ────────────────────────────────────────────────
        $parsed = $this->parseJsonResponse($dto->content);

        // ── 3. Persist to page ───────────────────────────────────────────────
        $this->persistRecommendations($page, $parsed, $dto->model);

        $this->logger->info('[PageAnalyzer] Analysis complete', [
            'page_id'    => $page->ID,
            'page_title' => $page->Title,
            'model'      => $dto->model,
            'tokens'     => $dto->totalTokens(),
        ]);

        return $parsed;
    }

    // =========================================================================
    // Prompt builders
    // =========================================================================

    /**
     * System prompt: forbids everything except raw JSON.
     * Temperature 0.4 + this instruction reliably suppresses markdown fences.
     */
    private function buildSystemPrompt(): string
    {
        return <<<PROMPT
        You are an expert in web SEO optimisation.
        Your sole task is to analyse the provided content and return recommendations.

        CRITICAL FORMATTING RULE:
        - Respond EXCLUSIVELY with a valid JSON object.
        - No text before or after the JSON.
        - No markdown formatting (no ```json blocks).
        - No comments, explanations, or preamble.
        - Only clean, valid JSON and nothing else.

        Required JSON structure:
        {
          "meta_title": "string, max 60 characters",
          "meta_description": "string, max 160 characters",
          "content": "string, optimised HTML content"
        }
        PROMPT;
    }

    /**
     * User-facing prompt: injects page data and focus keywords.
     * Repeats the JSON-only instruction as reinforcement.
     */
    private function buildPrompt(SiteTree $page): string
    {
        $focusKeywords = trim((string) $page->FocusKeywords);
        $currentTitle  = trim((string) $page->MetaTitle) ?: trim((string) $page->Title);
        $currentDesc   = trim((string) $page->MetaDescription);

        // Strip HTML tags for a clean text input to the model
        $contentText = strip_tags((string) $page->Content);
        // Truncate to avoid exceeding token limits on very long pages
        $contentText = mb_substr($contentText, 0, 3000);

        $titleMax = self::config()->get('meta_title_max');
        $descMax  = self::config()->get('meta_description_max');

        return <<<PROMPT
        Analyse the following web page and generate SEO recommendations.

        FOCUS KEYWORDS: {$focusKeywords}

        CURRENT META TITLE: {$currentTitle}
        CURRENT META DESCRIPTION: {$currentDesc}

        PAGE CONTENT:
        {$contentText}

        INSTRUCTIONS:
        1. Generate an optimised Meta Title (STRICTLY maximum {$titleMax} characters) that includes the focus keywords.
        2. Generate an optimised Meta Description (STRICTLY maximum {$descMax} characters) that encourages clicks and includes the keywords.
        3. Optimise the HTML page content for the focus keywords (H1, H2, paragraph structure). H1 is page title and it's in the template outside of this prompt and should not be changed. Only modify the content within the <p>, <h2>, <ul>, <ol> and similar tags. Do NOT add or remove entire sections of content, only optimise what is already there.

         Remember, your response MUST be a valid JSON object with keys: meta_title, meta_description, content.
         Do NOT include any explanatory text, markdown formatting, or non-JSON content.

        Respond EXCLUSIVELY with a valid JSON object with keys: meta_title, meta_description, content.
        PROMPT;
    }

    // =========================================================================
    // JSON parsing — three-layer defence
    // =========================================================================

    /**
     * Parse the AI response string into a validated associative array.
     *
     * Layer 1 — Strip markdown fences (```json ... ```)
     * Layer 2 — Extract first {...} block if model prepended explanation text
     * Layer 3 — Validate schema: required keys present and are non-empty strings
     *
     * @return array{meta_title: string, meta_description: string, content: string}
     * @throws PageAnalysisException
     */
    private function parseJsonResponse(string $raw): array
    {
        $cleaned = $this->stripMarkdownFences($raw);
        $jsonStr = $this->extractJsonBlock($cleaned);

        $decoded = json_decode($jsonStr, associative: true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->logger->warning('[PageAnalyzer] JSON parse failed', [
                'error' => json_last_error_msg(),
                'raw'   => mb_substr($raw, 0, 500),
            ]);

            throw new PageAnalysisException(
                message: sprintf(
                    'AI returned invalid JSON (%s). Raw response: %s',
                    json_last_error_msg(),
                    mb_substr($raw, 0, 300),
                ),
                reason: 'json_parse',
            );
        }

        return $this->validateAndSanitise($decoded, $raw);
    }

    /**
     * Layer 1: Remove ```json ... ``` or ``` ... ``` wrappers.
     * Some models include these despite instructions.
     */
    private function stripMarkdownFences(string $raw): string
    {
        // Remove opening fence: ```json or ```
        $stripped = preg_replace('/^```(?:json)?\s*/im', '', trim($raw));
        // Remove closing fence: ```
        $stripped = preg_replace('/\s*```\s*$/m', '', (string) $stripped);

        return trim((string) $stripped);
    }

    /**
     * Layer 2: Extract the first {...} block from the string.
     * Handles cases where the model prefixes explanation text before the JSON.
     */
    private function extractJsonBlock(string $text): string
    {
        // Find the outermost { ... } using a depth counter so nested braces work.
        $start = strpos($text, '{');
        if ($start === false) {
            return $text; // Let json_decode fail with a clear error
        }

        $depth  = 0;
        $length = strlen($text);

        for ($i = $start; $i < $length; $i++) {
            if ($text[$i] === '{') {
                $depth++;
            } elseif ($text[$i] === '}') {
                $depth--;
                if ($depth === 0) {
                    return substr($text, $start, $i - $start + 1);
                }
            }
        }

        // Unbalanced braces — return from start and let json_decode report the error
        return substr($text, $start);
    }

    /**
     * Layer 3: Validate required keys exist and are strings; sanitise lengths.
     *
     * @param  mixed  $decoded
     * @return array{meta_title: string, meta_description: string, content: string}
     * @throws PageAnalysisException
     */
    private function validateAndSanitise(mixed $decoded, string $raw): array
    {
        if (!is_array($decoded)) {
            throw new PageAnalysisException(
                message: 'AI response decoded to non-array type: ' . gettype($decoded),
                reason: 'json_schema',
            );
        }

        $requiredKeys = ['meta_title', 'meta_description', 'content'];
        $missing      = array_diff($requiredKeys, array_keys($decoded));

        if (!empty($missing)) {
            throw new PageAnalysisException(
                message: sprintf(
                    'AI JSON response missing required keys: [%s]. Got keys: [%s]. Raw: %s',
                    implode(', ', $missing),
                    implode(', ', array_keys($decoded)),
                    mb_substr($raw, 0, 300),
                ),
                reason: 'json_schema',
            );
        }

        $titleMax = self::config()->get('meta_title_max');
        $descMax  = self::config()->get('meta_description_max');

        return [
            // Hard-truncate to configured limits as a safety net
            'meta_title'       => mb_substr(trim((string) $decoded['meta_title']), 0, $titleMax),
            'meta_description' => mb_substr(trim((string) $decoded['meta_description']), 0, $descMax),
            // Content is HTML — keep as-is; the CMS HTMLText field will sanitise on output
            'content'          => trim((string) $decoded['content']),
        ];
    }

    // =========================================================================
    // Persistence
    // =========================================================================

    /**
     * Write parsed AI recommendations to the page's AIRecommended* fields.
     * Uses writeWithoutVersion() to avoid polluting the version history with
     * intermediate AI drafts — the editor explicitly applies changes.
     *
     * @param  array{meta_title: string, meta_description: string, content: string} $parsed
     */
    private function persistRecommendations(SiteTree $page, array $parsed, string $model): void
    {
        $page->AIRecommendedMetaTitle       = $parsed['meta_title'];
        $page->AIRecommendedMetaDescription = $parsed['meta_description'];
        $page->AIRecommendedContent         = $parsed['content'];
        $page->HasAIRecommendation          = true;
        $page->LastAnalysedAt               = date('Y-m-d H:i:s');
        $page->AnalysisModelUsed            = $model;

        // writeWithoutVersion: saves extension fields without creating a new
        // SiteTree version — the operator decides when to "Apply" and publish.
        $page->writeWithoutVersion();
    }

    // =========================================================================
    // Guards
    // =========================================================================

    /**
     * @throws PageAnalysisException  When the extension is not applied.
     */
    private function assertExtensionApplied(SiteTree $page): void
    {
        if (!$page->hasExtension(\Kalakotra\PageAnalyzer\Extensions\PageAnalyzerExtension::class)) {
            throw new PageAnalysisException(
                message: sprintf(
                    'PageAnalyzerExtension is not applied to %s. '
                    . 'Add it via YAML config.',
                    $page::class,
                ),
                reason: 'unknown',
            );
        }
    }
}
