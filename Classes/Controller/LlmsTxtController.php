<?php

declare(strict_types=1);

namespace WebVision\AiLlmsTxt\Controller;

use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Cache\CacheDataCollectorInterface;
use TYPO3\CMS\Core\Cache\CacheTag;
use TYPO3\CMS\Core\Error\Http\StatusException;
use TYPO3\CMS\Core\Http\PropagateResponseException;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Frontend\Cache\CacheInstruction;
use TYPO3\CMS\Frontend\ContentObject\ContentObjectRenderer;
use TYPO3\CMS\Frontend\Controller\ErrorController;
use WebVision\AiLlmsTxt\Repository\PageRepository;
use WebVision\AiLlmsTxt\Service\ConfigurationService;
use WebVision\AiLlmsTxt\Service\LlmsTxtGeneratorService;
use WebVision\AiLlmsTxt\Service\MarkdownConverterService;

/**
 * Controller for serving llms.txt content via TypoScript PAGE object
 *
 * This controller is kept thin - it only handles HTTP request/response
 * and delegates all business logic to dedicated service classes.
 */
class LlmsTxtController
{
    /**
     * Page type of llms.txt, see Configuration/TypoScript/setup.typoscript
     */
    public const LLMS_TXT_PAGE_TYPE = 1699;

    public function __construct(
        private readonly LlmsTxtGeneratorService $llmsTxtGenerator,
        private readonly ConfigurationService $configurationService,
        private readonly MarkdownConverterService $markdownConverter,
        private readonly PageRepository $pageRepository,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Generate llms.txt content for TypoScript USER object
     */
    #[\TYPO3\CMS\Core\Attribute\AsAllowedCallable]
    public function generateAction(string $content, array $conf, ServerRequestInterface $request): string
    {
        $this->configurationService->setRequest($request);

        try {
            $currentPageId = $this->configurationService->getCurrentPageId();
            $this->applyCacheLifetimeToPageCache($request);
            return $this->llmsTxtGenerator->generateLlmsTxt($currentPageId);
        } catch (\Exception $e) {
            $this->logger->error('Failed to generate llms.txt content', ['exception' => $e]);
            $this->disablePageCache($request, 'llms.txt generation failed');

            // Return generic error message in llms.txt format - never leak exception details
            return "llmstxt: 1.0\nsite: " . $this->configurationService->getSiteUrl() . "\nerror: Failed to generate content\n";
        }
    }

    /**
     * Render the link from the HTML pages of a site to its llms.txt, for page.headerData
     *
     * The URL comes from the router, so it respects the site's base path and route
     * enhancers. llms.txt lists the default language, so all languages link to that one.
     *
     * @param array<string, mixed> $conf
     */
    #[\TYPO3\CMS\Core\Attribute\AsAllowedCallable]
    public function renderAlternateLink(string $content, array $conf, ServerRequestInterface $request): string
    {
        $site = $request->getAttribute('site');
        if (!$site instanceof Site) {
            return '';
        }
        $this->configurationService->setRequest($request);

        try {
            if (!$this->configurationService->isEnabled()) {
                return '';
            }
            $url = (string)$site->getRouter()->generateUri(
                $site->getRootPageId(),
                ['_language' => $site->getDefaultLanguage(), 'type' => self::LLMS_TXT_PAGE_TYPE]
            );
        } catch (\Exception $e) {
            $this->logger->warning('Failed to generate the link to llms.txt', ['exception' => $e]);
            return '';
        }

        return '<link rel="alternate" type="text/plain" href="' . htmlspecialchars($url) . '" />';
    }

    /**
     * Apply llmsTxtCacheLifetime to TYPO3's page cache, which stores the llms.txt response.
     *
     * Both page types are cached USER objects, so TYPO3 keeps the rendered llms.txt in its
     * page cache regardless of the extension's own cache. That entry belongs to the site
     * root page, and TYPO3 only clears it when the root page itself changes: edits further
     * down the tree would stay invisible for the whole page cache lifetime (a day by
     * default). Tagging the entry "pages" lets DataHandler clear it whenever any page record
     * is saved, and the tag's lifetime caps how long it is kept. A lifetime of 0 keeps
     * llms.txt out of the page cache entirely, so it really is generated on every request.
     */
    protected function applyCacheLifetimeToPageCache(ServerRequestInterface $request): void
    {
        $cacheLifetime = $this->configurationService->getCacheLifetime();
        if ($cacheLifetime <= 0) {
            $this->disablePageCache($request, 'llms.txt caching is disabled (llmsTxtCacheLifetime)');
            return;
        }

        $cacheDataCollector = $request->getAttribute('frontend.cache.collector');
        if ($cacheDataCollector instanceof CacheDataCollectorInterface) {
            $cacheDataCollector->addCacheTags(new CacheTag('pages', $cacheLifetime));
        }
    }

    /**
     * Keep the current response out of TYPO3's page cache.
     *
     * Used for error responses in particular: cached, a transient failure would keep being
     * served as an error message for the full page cache lifetime.
     */
    protected function disablePageCache(ServerRequestInterface $request, string $reason): void
    {
        $cacheInstruction = $request->getAttribute('frontend.cache.instruction');
        if ($cacheInstruction instanceof CacheInstruction) {
            $cacheInstruction->disableCache('EXT:ai_llms_txt: ' . $reason);
        }
    }

    /**
     * Render current page as Markdown by leveraging TYPO3's frontend rendering
     * This approach uses TYPO3's normal rendering pipeline to get ALL content
     * from all column positions (colPos 0, 1, 100+)
     *
     * @throws PropagateResponseException if Markdown output is not allowed for this page
     */
    #[\TYPO3\CMS\Core\Attribute\AsAllowedCallable]
    public function renderPageAsMarkdown(string $content, array $conf, ServerRequestInterface $request): string
    {
        $this->configurationService->setRequest($request);

        try {
            $pageId = $this->configurationService->getCurrentPageId();
            $page = $this->pageRepository->findById($pageId, $request->getAttribute('language'));

            $this->assertMarkdownOutputIsAllowed($request, $page);

            $pageHtml = $this->getRenderedPageContent($request, $pageId, $page);

            if (empty($pageHtml)) {
                return "# Error\n\nNo page content could be rendered.\n";
            }

            $markdown = $this->markdownConverter->convertHtmlToMarkdown($pageHtml);

            if (empty(trim($markdown))) {
                $this->disablePageCache($request, 'Markdown conversion failed');
                return "# Error\n\nPage rendered but conversion to Markdown failed.\n";
            }

            return $markdown;

        } catch (PropagateResponseException|StatusException $e) {
            // Access decision - must reach the middleware stack, not be turned into a body.
            // StatusException covers ErrorController's fallback of throwing a
            // PageNotFoundException when it cannot render an error page itself.
            throw $e;
        } catch (\Exception $e) {
            $this->logger->error('Failed to render page as Markdown', ['exception' => $e]);
            $this->disablePageCache($request, 'Markdown rendering failed');

            // Generic message only - exception messages can carry SQL statements and
            // absolute filesystem paths, and this endpoint is publicly reachable.
            return "# Error\n\nFailed to render page.\n";
        }
    }

    /**
     * Guard the Markdown endpoint against serving content it must not expose.
     *
     * Without this the `.md` representation stays fully readable even when the site
     * has switched the feature off, and for pages that are explicitly excluded from
     * indexing - neither of which is signalled anywhere in the plain text response.
     *
     * @param array<string, mixed> $page Page record as returned by PageRepository::findById()
     * @throws PropagateResponseException
     */
    protected function assertMarkdownOutputIsAllowed(ServerRequestInterface $request, array $page): void
    {
        if (!$this->configurationService->isEnabled()) {
            throw $this->pageNotFound($request, 'Markdown output is disabled for this site.');
        }

        // Pages flagged no_index are already kept out of llms.txt by PageRepository;
        // serving them as Markdown would reintroduce exactly what the flag forbids.
        if (!empty($page['no_index'])) {
            throw $this->pageNotFound($request, 'Markdown output is not available for pages excluded from indexing.');
        }
    }

    protected function pageNotFound(ServerRequestInterface $request, string $message): PropagateResponseException
    {
        return new PropagateResponseException(
            GeneralUtility::makeInstance(ErrorController::class)->pageNotFoundAction($request, $message),
            1769076609
        );
    }

    /**
     * Get the fully rendered page content from TYPO3's frontend rendering
     * This captures ALL content elements from all column positions
     *
     * @param array<string, mixed> $page Page record as returned by PageRepository::findById()
     */
    protected function getRenderedPageContent(ServerRequestInterface $request, int $pageId, array $page): string
    {
        $cObject = GeneralUtility::makeInstance(ContentObjectRenderer::class);
        $cObject->setRequest($request);
        $cObject->start([], 'pages');

        // Render ALL content elements from ALL column positions
        // This ensures we capture everything on the page even third-party extensions
        $where = '{#deleted}=0 AND {#hidden}=0';
        // b13/container renders the children of a container inside the container. Rendered on
        // their own as well, as elements of their column position, they would appear twice.
        if (GeneralUtility::makeInstance(TcaSchemaFactory::class)->get('tt_content')->hasField('tx_container_parent')) {
            $where .= ' AND {#tx_container_parent}=0';
        }
        $contentConfiguration = [
            'table' => 'tt_content',
            'select.' => [
                'orderBy' => 'colPos, sorting',
                'where' => $where,
                'pidInList' => (string)$pageId,
            ],
        ];
        $renderedContent = $this->renderNonCacheableContent(
            $request,
            $cObject->cObjGetSingle('CONTENT', $contentConfiguration)
        );

        $displayTitle = !empty($page['seo_title']) ? $page['seo_title'] : ($page['title'] ?? '');

        return $this->composePageHtml((string)$displayTitle, (string)($page['description'] ?? ''), $renderedContent);
    }

    /**
     * Render the non-cacheable content objects in the HTML of the page right away.
     *
     * A non-cacheable content object - USER_INT, COA_INT, or a plugin whose action is not
     * cacheable - renders as a placeholder, "<!--INT_SCRIPT.(hash)-->", which TYPO3 replaces
     * after the page has been cached. The Markdown version is converted from the HTML before
     * that, and the placeholder, an HTML comment, did not survive the conversion: whatever
     * such a plugin renders, a list of study programmes for example, was missing from the
     * Markdown of its page.
     *
     * The placeholders are replaced here the way TYPO3's RequestHandler does it, also those the
     * replacement adds. What these objects render may depend on the request or the visitor, and
     * on the HTML page it is never cached either, so a page with any of them is kept out of the
     * page cache.
     */
    protected function renderNonCacheableContent(ServerRequestInterface $request, string $html): string
    {
        $replaced = 0;
        do {
            $html = (string)preg_replace_callback(
                '/<!--(INT_SCRIPT\.[0-9a-f]{32})-->/',
                fn (array $matches): string => $this->renderNonCacheableObject(
                    $request,
                    $this->takeNonCacheableObject($request, $matches[1])
                ),
                $html,
                -1,
                $count
            );
            $replaced += $count;
        } while ($count > 0);

        if ($replaced > 0) {
            $this->disablePageCache($request, 'the page has non-cacheable content');
        }

        return $html;
    }

    /**
     * What TYPO3 registered for the placeholder $key: in TYPO3 14 in the page parts of the
     * request, in TYPO3 13 in TypoScriptFrontendController. TYPO3 13 would render it again
     * from there, so it is removed. TYPO3 14 has no way to remove it, it just does not find
     * the placeholder in the Markdown any more.
     *
     * Neither class exists in both versions, so they are only used through their methods.
     *
     * @return array<string, mixed>|null
     */
    protected function takeNonCacheableObject(ServerRequestInterface $request, string $key): ?array
    {
        $pageParts = $request->getAttribute('frontend.page.parts');
        if (is_object($pageParts) && method_exists($pageParts, 'getNotCachedContentElementRegistry')) {
            foreach ((array)$pageParts->getNotCachedContentElementRegistry() as $nonCacheable) {
                if (is_array($nonCacheable) && ($nonCacheable['substKey'] ?? null) === $key) {
                    return $nonCacheable;
                }
            }

            return null;
        }

        $frontendController = $request->getAttribute('frontend.controller');
        if (!is_object($frontendController) || !property_exists($frontendController, 'config')
            || !is_array($frontendController->config)
        ) {
            return null;
        }
        $nonCacheable = $frontendController->config['INTincScript'][$key] ?? null;
        unset($frontendController->config['INTincScript'][$key]);

        return is_array($nonCacheable) ? $nonCacheable : null;
    }

    /**
     * @param array<string, mixed>|null $nonCacheable
     * @see \TYPO3\CMS\Frontend\Http\RequestHandler::processNonCacheableContentPartsAndSubstituteContentMarkers()
     */
    protected function renderNonCacheableObject(ServerRequestInterface $request, ?array $nonCacheable): string
    {
        if ($nonCacheable === null) {
            return '';
        }
        if (isset($nonCacheable['cObjData'])) {
            // TYPO3 14: the state of the ContentObjectRenderer
            $cObject = GeneralUtility::makeInstance(ContentObjectRenderer::class);
            $cObject->setRequest($request);
            $cObject->updateState(unserialize((string)$nonCacheable['cObjData'], ['allowed_classes' => false]));
        } else {
            // TYPO3 13: the ContentObjectRenderer itself, serialized in this request while the
            // content above was rendered - never data from outside. ContentObjectRenderer has
            // __wakeup(), so all classes are allowed, as TYPO3 does it.
            $cObject = unserialize((string)($nonCacheable['cObj'] ?? ''), ['allowed_classes' => true]);
            if (!$cObject instanceof ContentObjectRenderer) {
                return '';
            }
            $cObject->setRequest($request);
        }
        $conf = is_array($nonCacheable['conf'] ?? null) ? $nonCacheable['conf'] : [];

        return (string)match ($nonCacheable['type'] ?? null) {
            'COA' => $cObject->cObjGetSingle('COA', $conf),
            'FUNC' => $cObject->cObjGetSingle('USER', $conf),
            'POSTUSERFUNC' => $cObject->callUserFunction((string)$nonCacheable['postUserFunc'], $conf, (string)($nonCacheable['content'] ?? '')),
            default => '',
        };
    }

    /**
     * Put the page title and description in front of the rendered content.
     *
     * If the first heading of the content is already a main heading (e.g. a header content
     * element with layout 1), the page title is left out to avoid a second <h1>, and the
     * description is placed below that heading instead.
     */
    protected function composePageHtml(string $title, string $description, string $renderedContent): string
    {
        $descriptionHtml = '';
        if ($description !== '') {
            // A literal ">" in the HTML would stay encoded as "&gt;" in the Markdown, see MarkdownConverterService
            $descriptionHtml = '<blockquote class="page-description"><p>' . htmlspecialchars($description) . '</p></blockquote>';
        }

        $endOfMainHeading = false;
        if (preg_match('/<h([1-6])[\s>]/i', $renderedContent, $matches, PREG_OFFSET_CAPTURE) === 1
            && $matches[1][0] === '1'
        ) {
            $endOfMainHeading = stripos($renderedContent, '</h1>', $matches[0][1]);
        }
        if ($endOfMainHeading !== false) {
            return substr_replace($renderedContent, $descriptionHtml, $endOfMainHeading + strlen('</h1>'), 0);
        }

        $html = '';
        if ($title !== '') {
            $html .= '<h1>' . htmlspecialchars($title) . '</h1>';
        }

        return $html . $descriptionHtml . $renderedContent;
    }
}
