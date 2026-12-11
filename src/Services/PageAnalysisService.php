<?php

declare(strict_types=1);

namespace Kalakotra\PageAnalyzer\Services;

use Psr\Log\LoggerInterface;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;
use Kalakotra\AIGateway\Exceptions\AIProviderException;
use Kalakotra\AIGateway\Services\AIGatewayService;
use Kalakotra\PageAnalyzer\Extensions\PageAnalyzerExtension;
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

    private const CONTENT_TEXT_MAX = 3000;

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

    /**
     * Token limit for AI response generation.
     * @config
     */
    private static int $max_tokens = 2048;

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
                'max_tokens'     => $this->resolveMaxTokens(),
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
        You are an experienced SEO content expert specializing in business startups, self-employment, and consulting for sole proprietorships in Lower Austria.
        Your sole task is to analyse the provided content and return best in class recommendations.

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
        "meta_keywords": "comma seperated list of keywords/phrases, max 5",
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

        $contentText = $this->buildContentTextFromRenderedPage($page);

        $titleMax = self::config()->get('meta_title_max');
        $descMax  = self::config()->get('meta_description_max');

        return <<<PROMPT
        Analyse the webpage excerpt and generate SEO recommendations.

        FOCUS KEYWORDS: {$focusKeywords}

        PAGE URL: {$page->Link()}

        ## INSTRUCTIONS:
        1. Generate an optimised Meta-Title.
        2. Generate an optimised Meta-Description.
        3. Generate relevant Meta-Keywords.
        4. Optimise the HTML webpage excerpt.

        ### Requirements for Meta-Descriptions
        1. Character limit: Maximum of 160 characters (including spaces)
        2. SEO optimization: Use relevant keywords or popular synonyms for the main keyword from the input data
        3. User-friendliness: Write in an engaging and understandable style, and use special characters such as checkmarks for formatting
        4. Call-to-action: Include subtle calls to action where possible
        5. Completeness: Avoid truncated sentences at the end

        ### Requirements for Meta-Titles
        1. Character limit: 51 to 60 characters, including spaces
        2. SEO optimization: Includes the relevant main keyword (preferably at the beginning)
        3. User-friendliness: Write in a meaningful, engaging, unique, and understandable way

        ### Procedure for Meta content
        1. Identify the most important keywords from the page title, page url path, focus keywords (if any) and webpage excerpt
        2. Summarize the core content in a concise sentence
        3. Add value or a call-to-action, if appropriate
        4. Check the character count (max. 160) for the meta description
        5. Check the character count (max. 60) for the title
        6. Optimize for readability and relevance

        ### Requirements for webpage content
        1. Optimize the text:
        - Snappy page title and intro text
        - Clearly structured (paragraphs, subheadings)
        - Easy to understand and focused on benefits
        - Optimize for readability and relevance
        - SEO-optimized (natural keyword integration, no over-optimization)
        - Tone: professional, trustworthy, yet warm and approachable
        - Target audience: founders and sole proprietors
        2. Pay special attention to:
        - Clear value proposition
        - Concrete benefits for customers
        - Building trust
        - Calls to action
        3. Use FAQ-style if appropriate
        4. Only modify the content within paragraphs, headings, lists and similar tags.
        5. Do NOT use Emoji's or excessive dashes
        6. Do NOT remove entire sections of content, only optimise what is already there.
        7. Keep the page flow, structure and embedded elements like media (images, video) or iframes.

        Respond EXCLUSIVELY with a valid JSON object with keys: meta_keywords, meta_title, meta_description, content.
        Do NOT include any explanatory or reasoning text, markdown formatting, or non-JSON content.

        WEBPAGE EXCERPT:
        {$contentText}
        PROMPT;
    }

    /**
     * Build analysis text from page content without issuing internal test requests.
     *
    * This avoids side effects of Director::test() inside CMS runtime while still
    * preferring rendered frontend HTML from the live URL.
     */
    private function buildContentTextFromRenderedPage(SiteTree $page): string
    {
        $content = (string) $page->Content;
        $fallback = $this->normaliseText(
            mb_substr($this->stripLayoutTags($content), 0, self::CONTENT_TEXT_MAX)
        );

        $absoluteUrl = $this->resolveAbsolutePageUrl($page);
        $renderedHtml = $this->fetchRenderedHtml($absoluteUrl);

        if ($renderedHtml === null) {
            $this->logger->debug('[PageAnalyzer] Rendered HTML unavailable, using Content fallback', [
                'page_id' => $page->ID,
                'url'     => $absoluteUrl,
            ]);

            return $fallback;
        }

        // Prefer explicitly marked sections if present.
        $mainHtml = $this->extractAiCheckInnerHtml($renderedHtml);
        if ($mainHtml === null) {
            // If no data-aicheck exists, still use full rendered HTML as requested.
            $mainHtml = $renderedHtml;
        }

        $mainText = $this->normaliseText(
            mb_substr($this->stripLayoutTags($mainHtml), 0, self::CONTENT_TEXT_MAX)
        );

        return $mainText !== '' ? $mainText : $fallback;
    }

    /**
     * Resolve an absolute URL for the page for outbound HTTP rendering fetches.
     */
    private function resolveAbsolutePageUrl(SiteTree $page): string
    {
        $absolute = trim((string) $page->AbsoluteLink());

        if ($absolute !== '') {
            return $absolute;
        }

        return (string) $page->Link();
    }

    /**
     * Fetch rendered HTML via outbound HTTP without mutating SilverStripe globals.
     */
    private function fetchRenderedHtml(string $url): ?string
    {
        $html = $this->fetchRenderedHtmlViaStream($url);
        if ($html !== null) {
            return $html;
        }

        return $this->fetchRenderedHtmlViaCurl($url);
    }

    private function fetchRenderedHtmlViaStream(string $url): ?string
    {
        if (!ini_get('allow_url_fopen')) {
            return null;
        }

        $context = stream_context_create([
            'http' => [
                'method'        => 'GET',
                'timeout'       => 8,
                'ignore_errors' => true,
                'header'        => "Accept: text/html\r\nUser-Agent: PageAnalyzer/1.0\r\n",
            ],
        ]);

        $html = @file_get_contents($url, false, $context);
        if ($html === false || trim($html) === '') {
            return null;
        }

        $status = $this->extractHttpStatusCode($http_response_header ?? []);
        if ($status >= 400) {
            return null;
        }

        return (string) $html;
    }

    private function fetchRenderedHtmlViaCurl(string $url): ?string
    {
        if (!function_exists('curl_init')) {
            return null;
        }

        $handle = curl_init($url);
        if ($handle === false) {
            return null;
        }

        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_HTTPHEADER     => ['Accept: text/html'],
            CURLOPT_USERAGENT      => 'PageAnalyzer/1.0',
        ]);

        $response = curl_exec($handle);
        $status   = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        curl_close($handle);

        if (!is_string($response) || trim($response) === '' || $status >= 400) {
            return null;
        }

        return $response;
    }

    private function extractHttpStatusCode(array $responseHeaders): int
    {
        foreach ($responseHeaders as $header) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})/i', (string) $header, $matches)) {
                return (int) $matches[1];
            }
        }

        return 0;
    }

    /**
     * Ensure max_tokens sent to provider is always valid (> 0).
     */
    private function resolveMaxTokens(): int
    {
        $configured = (int) self::config()->get('max_tokens');

        if ($configured < 1) {
            $this->logger->warning('[PageAnalyzer] Invalid max_tokens config detected, using fallback', [
                'configured' => $configured,
                'fallback'   => 2048,
            ]);

            return 2048;
        }

        return $configured;
    }

    /**
     * Remove layout/structural tags (div, section, nav, …) but preserve semantic
     * content tags (p, h1–h6, ul, ol, li, a, strong, em, …) so the model
     * sees the readable HTML structure without irrelevant wrapper markup.
     *
     * Tags whose content should also be removed (script, style) are stripped
     * with their content first, before the allow-list pass.
     */
    private function stripLayoutTags(string $html): string
    {
        // 1. Remove script/style blocks entirely (content + tag).
        $html = (string) preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', '', $html);

        // 2. Strip all tags except the semantic allow-list.
        //    Layout tags (div, section, article, header, footer, nav, aside,
        //    main, figure, form, fieldset, label, …) are removed but their
        //    text content is kept because strip_tags only removes the tags.
        return strip_tags($html, [
            'p', 'br',
            'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
            'ul', 'ol', 'li',
            'a', 'strong', 'b', 'em', 'i', 'u', 's',
            'span', 'small', 'abbr', 'cite', 'q',
            'table', 'thead', 'tbody', 'tr', 'th', 'td',
            'blockquote', 'figure', 'figcaption',
            'img',
        ]);
    }

    /**
     * Concatenate innerHTML of every element carrying the data-aicheck attribute.
     * Uses DOMDocument so nested same-tag elements are handled correctly.
     */
    private function extractAiCheckInnerHtml(string $html): ?string
    {
        $doc = new \DOMDocument();

        // Suppress parser warnings for real-world HTML; force UTF-8 encoding.
        @$doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR);

        $xpath = new \DOMXPath($doc);

        // Find all elements with a data-aicheck attribute (any tag, any value).
        $nodes = $xpath->query('//*[@data-aicheck]');

        if ($nodes === false || $nodes->length === 0) {
            return null;
        }

        $parts = [];
        foreach ($nodes as $node) {
            $inner = '';
            foreach ($node->childNodes as $child) {
                $inner .= $doc->saveHTML($child);
            }
            $inner = trim($inner);
            if ($inner !== '') {
                $parts[] = $inner;
            }
        }

        return $parts !== [] ? implode("\n", $parts) : null;
    }

    /**
     * Compress whitespace to keep prompt compact and token-efficient.
     */
    private function normaliseText(string $text): string
    {
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

        return trim($text);
    }

    /**
     * Remove ASCII control chars that are invalid in JSON strings.
     */
    private function stripInvalidControlChars(string $value): string
    {
        return (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', ' ', $value);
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

        // Retry once after stripping invalid control chars.
        if (json_last_error() !== JSON_ERROR_NONE) {
            $sanitised = $this->stripInvalidControlChars($jsonStr);
            if ($sanitised !== $jsonStr) {
                $decoded = json_decode($sanitised, associative: true);
                $jsonStr = $sanitised;
            }
        }

        if (json_last_error() !== JSON_ERROR_NONE) {
            $jsonError = json_last_error_msg();
            $likelyTruncated = !str_ends_with(rtrim($jsonStr), '}');

            $this->logger->warning('[PageAnalyzer] JSON parse failed', [
                'error' => $jsonError,
                'likely_truncated' => $likelyTruncated,
                'raw'   => mb_substr($raw, 0, 500),
            ]);

            throw new PageAnalysisException(
                message: sprintf(
                    'AI returned invalid JSON (%s). Raw response: %s',
                    $jsonError,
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
        if (!$page->hasExtension(PageAnalyzerExtension::class)) {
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
