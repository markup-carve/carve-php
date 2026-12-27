<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use LogicException;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;

/**
 * The classes a host may use. Everything else in `MarkupCarve\Carve` is internal and may change in any release.
 */
final class PublicSurface
{
    /**
     * @var array<string, string> Class to its role; `extension` marks the extension host (extensions.md), frozen as of 0.2.1.
     */
    public const CLASSES = [
        'MarkupCarve\Carve\Carve' => 'entry',
        'MarkupCarve\Carve\CarveEngine' => 'entry',
        'MarkupCarve\Carve\Ast\Node' => 'tree',
        'MarkupCarve\Carve\Ast\BlockNode' => 'tree',
        'MarkupCarve\Carve\Ast\InlineNode' => 'tree',
        'MarkupCarve\Carve\Ast\BlockContent' => 'tree',
        'MarkupCarve\Carve\Ast\Attributed' => 'tree',
        'MarkupCarve\Carve\Ast\InlineContent' => 'tree',
        'MarkupCarve\Carve\Ast\NodeType' => 'tree',
        'MarkupCarve\Carve\Ast\NodeWalker' => 'tree',
        'MarkupCarve\Carve\Ast\TreeBuilder' => 'tree',
        'MarkupCarve\Carve\Ast\Enum\AdmonitionKind' => 'tree',
        'MarkupCarve\Carve\Ast\Enum\BlockExtensionForm' => 'tree',
        'MarkupCarve\Carve\Ast\Enum\BulletChar' => 'tree',
        'MarkupCarve\Carve\Ast\Enum\CitationForm' => 'tree',
        'MarkupCarve\Carve\Ast\Enum\CommentForm' => 'tree',
        'MarkupCarve\Carve\Ast\Enum\Dir' => 'tree',
        'MarkupCarve\Carve\Ast\Enum\DirectiveKind' => 'tree',
        'MarkupCarve\Carve\Ast\Enum\DocumentStage' => 'tree',
        'MarkupCarve\Carve\Ast\Enum\InlineExtensionForm' => 'tree',
        'MarkupCarve\Carve\Ast\Enum\ListSpacing' => 'tree',
        'MarkupCarve\Carve\Ast\Enum\OrderedDelimiter' => 'tree',
        'MarkupCarve\Carve\Ast\Enum\OrderedStyle' => 'tree',
        'MarkupCarve\Carve\Ast\Enum\ParagraphRole' => 'tree',
        'MarkupCarve\Carve\Ast\Enum\RefForm' => 'tree',
        'MarkupCarve\Carve\Ast\Enum\RunningPlacement' => 'tree',
        'MarkupCarve\Carve\Ast\Enum\SmartPunctuationKind' => 'tree',
        'MarkupCarve\Carve\Ast\Enum\SnippetMode' => 'tree',
        'MarkupCarve\Carve\Ast\Enum\StyleAlignment' => 'tree',
        'MarkupCarve\Carve\Ast\Enum\StyleDirection' => 'tree',
        'MarkupCarve\Carve\Ast\Enum\TableAlign' => 'tree',
        'MarkupCarve\Carve\Ast\Enum\TableCellScope' => 'tree',
        'MarkupCarve\Carve\Ast\Enum\TableCellSpan' => 'tree',
        'MarkupCarve\Carve\Ast\Enum\TableVerticalAlign' => 'tree',
        'MarkupCarve\Carve\Ast\Enum\TargetKind' => 'tree',
        'MarkupCarve\Carve\Ast\Enum\TaskMark' => 'tree',
        'MarkupCarve\Carve\Ast\Enum\TocTarget' => 'tree',
        'MarkupCarve\Carve\Ast\Enum\XrefDisplay' => 'tree',
        'MarkupCarve\Carve\Ast\Enum\XrefNamespace' => 'tree',
        'MarkupCarve\Carve\Ast\Node\Abbreviation' => 'tree',
        'MarkupCarve\Carve\Ast\Node\AbbreviationDef' => 'tree',
        'MarkupCarve\Carve\Ast\Node\Admonition' => 'tree',
        'MarkupCarve\Carve\Ast\Node\Autolink' => 'tree',
        'MarkupCarve\Carve\Ast\Node\BlockExtension' => 'tree',
        'MarkupCarve\Carve\Ast\Node\BlockQuote' => 'tree',
        'MarkupCarve\Carve\Ast\Node\Caption' => 'tree',
        'MarkupCarve\Carve\Ast\Node\CaptionNumber' => 'tree',
        'MarkupCarve\Carve\Ast\Node\CellParagraph' => 'tree',
        'MarkupCarve\Carve\Ast\Node\Citation' => 'tree',
        'MarkupCarve\Carve\Ast\Node\CitationDefinition' => 'tree',
        'MarkupCarve\Carve\Ast\Node\CitationGroup' => 'tree',
        'MarkupCarve\Carve\Ast\Node\Code' => 'tree',
        'MarkupCarve\Carve\Ast\Node\CodeBlock' => 'tree',
        'MarkupCarve\Carve\Ast\Node\Comment' => 'tree',
        'MarkupCarve\Carve\Ast\Node\CriticComment' => 'tree',
        'MarkupCarve\Carve\Ast\Node\DefinitionDescription' => 'tree',
        'MarkupCarve\Carve\Ast\Node\DefinitionList' => 'tree',
        'MarkupCarve\Carve\Ast\Node\DefinitionTerm' => 'tree',
        'MarkupCarve\Carve\Ast\Node\Delete' => 'tree',
        'MarkupCarve\Carve\Ast\Node\Directive' => 'tree',
        'MarkupCarve\Carve\Ast\Node\Div' => 'tree',
        'MarkupCarve\Carve\Ast\Node\Document' => 'tree',
        'MarkupCarve\Carve\Ast\Node\Emphasis' => 'tree',
        'MarkupCarve\Carve\Ast\Node\FigureGroup' => 'tree',
        'MarkupCarve\Carve\Ast\Node\Footnote' => 'tree',
        'MarkupCarve\Carve\Ast\Node\FootnoteRef' => 'tree',
        'MarkupCarve\Carve\Ast\Node\Frontmatter' => 'tree',
        'MarkupCarve\Carve\Ast\Node\HardBreak' => 'tree',
        'MarkupCarve\Carve\Ast\Node\Heading' => 'tree',
        'MarkupCarve\Carve\Ast\Node\Highlight' => 'tree',
        'MarkupCarve\Carve\Ast\Node\Image' => 'tree',
        'MarkupCarve\Carve\Ast\Node\IncludeNode' => 'tree',
        'MarkupCarve\Carve\Ast\Node\InlineExtension' => 'tree',
        'MarkupCarve\Carve\Ast\Node\InlineFootnote' => 'tree',
        'MarkupCarve\Carve\Ast\Node\Insert' => 'tree',
        'MarkupCarve\Carve\Ast\Node\LeafExtension' => 'tree',
        'MarkupCarve\Carve\Ast\Node\Line' => 'tree',
        'MarkupCarve\Carve\Ast\Node\LineBlock' => 'tree',
        'MarkupCarve\Carve\Ast\Node\Link' => 'tree',
        'MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition' => 'tree',
        'MarkupCarve\Carve\Ast\Node\ListItem' => 'tree',
        'MarkupCarve\Carve\Ast\Node\ListNode' => 'tree',
        'MarkupCarve\Carve\Ast\Node\LiteralInline' => 'tree',
        'MarkupCarve\Carve\Ast\Node\Math' => 'tree',
        'MarkupCarve\Carve\Ast\Node\Mention' => 'tree',
        'MarkupCarve\Carve\Ast\Node\NonBreakingSpace' => 'tree',
        'MarkupCarve\Carve\Ast\Node\Paragraph' => 'tree',
        'MarkupCarve\Carve\Ast\Node\RawBlock' => 'tree',
        'MarkupCarve\Carve\Ast\Node\RawInline' => 'tree',
        'MarkupCarve\Carve\Ast\Node\Ruby' => 'tree',
        'MarkupCarve\Carve\Ast\Node\RubyPair' => 'tree',
        'MarkupCarve\Carve\Ast\Node\Section' => 'tree',
        'MarkupCarve\Carve\Ast\Node\SmallCaps' => 'tree',
        'MarkupCarve\Carve\Ast\Node\SmartPunctuation' => 'tree',
        'MarkupCarve\Carve\Ast\Node\SnippetDefinition' => 'tree',
        'MarkupCarve\Carve\Ast\Node\SnippetUse' => 'tree',
        'MarkupCarve\Carve\Ast\Node\SoftBreak' => 'tree',
        'MarkupCarve\Carve\Ast\Node\Span' => 'tree',
        'MarkupCarve\Carve\Ast\Node\Strike' => 'tree',
        'MarkupCarve\Carve\Ast\Node\Strong' => 'tree',
        'MarkupCarve\Carve\Ast\Node\Subscript' => 'tree',
        'MarkupCarve\Carve\Ast\Node\Superscript' => 'tree',
        'MarkupCarve\Carve\Ast\Node\Symbol' => 'tree',
        'MarkupCarve\Carve\Ast\Node\Table' => 'tree',
        'MarkupCarve\Carve\Ast\Node\TableBody' => 'tree',
        'MarkupCarve\Carve\Ast\Node\TableCell' => 'tree',
        'MarkupCarve\Carve\Ast\Node\TableColumn' => 'tree',
        'MarkupCarve\Carve\Ast\Node\TableFoot' => 'tree',
        'MarkupCarve\Carve\Ast\Node\TableHead' => 'tree',
        'MarkupCarve\Carve\Ast\Node\TableRow' => 'tree',
        'MarkupCarve\Carve\Ast\Node\Tag' => 'tree',
        'MarkupCarve\Carve\Ast\Node\Text' => 'tree',
        'MarkupCarve\Carve\Ast\Node\ThematicBreak' => 'tree',
        'MarkupCarve\Carve\Ast\Node\Underline' => 'tree',
        'MarkupCarve\Carve\Ast\Node\Xref' => 'tree',
        'MarkupCarve\Carve\Ast\Value\Attributes' => 'tree',
        'MarkupCarve\Carve\Ast\Value\BlockExtensionPayloadItem' => 'tree',
        'MarkupCarve\Carve\Ast\Value\BlockExtensionSource' => 'tree',
        'MarkupCarve\Carve\Ast\Value\CarveAnnotation' => 'tree',
        'MarkupCarve\Carve\Ast\Value\CarveSource' => 'tree',
        'MarkupCarve\Carve\Ast\Value\CarveSourceImporter' => 'tree',
        'MarkupCarve\Carve\Ast\Value\CarveSourceLocator' => 'tree',
        'MarkupCarve\Carve\Ast\Value\CarveStyleNode' => 'tree',
        'MarkupCarve\Carve\Ast\Value\CarveStyleRoot' => 'tree',
        'MarkupCarve\Carve\Ast\Value\CarveStyleRootNamedStyles' => 'tree',
        'MarkupCarve\Carve\Ast\Value\CarveStyleRootNamedStylesItem' => 'tree',
        'MarkupCarve\Carve\Ast\Value\CarveStyleRootPage' => 'tree',
        'MarkupCarve\Carve\Ast\Value\CarveStyleRootPageMarginsPt' => 'tree',
        'MarkupCarve\Carve\Ast\Value\CitationLocator' => 'tree',
        'MarkupCarve\Carve\Ast\Value\DataValue' => 'tree',
        'MarkupCarve\Carve\Ast\Value\DocumentData' => 'tree',
        'MarkupCarve\Carve\Ast\Value\DocumentExtensionsItem' => 'tree',
        'MarkupCarve\Carve\Ast\Value\DocumentResourcesItem' => 'tree',
        'MarkupCarve\Carve\Ast\Value\IncludeNodeOptions' => 'tree',
        'MarkupCarve\Carve\Ast\Value\InlineExtensionPayloadItem' => 'tree',
        'MarkupCarve\Carve\Ast\Value\InlineExtensionSource' => 'tree',
        'MarkupCarve\Carve\Ast\Value\JsonValue' => 'tree',
        'MarkupCarve\Carve\Ast\Value\ListItemTask' => 'tree',
        'MarkupCarve\Carve\Ast\Value\ListNodeMarker' => 'tree',
        'MarkupCarve\Carve\Ast\Value\ListNodeMarkerBullet' => 'tree',
        'MarkupCarve\Carve\Ast\Value\ListNodeMarkerOrdered' => 'tree',
        'MarkupCarve\Carve\Ast\Value\Metadata' => 'tree',
        'MarkupCarve\Carve\Ast\Value\MetadataBibliography' => 'tree',
        'MarkupCarve\Carve\Ast\Value\MetadataRoot' => 'tree',
        'MarkupCarve\Carve\Ast\Value\MetadataRootBibliography' => 'tree',
        'MarkupCarve\Carve\Ast\Value\MetadataRootFields' => 'tree',
        'MarkupCarve\Carve\Ast\Value\MetadataRootFootersItem' => 'tree',
        'MarkupCarve\Carve\Ast\Value\MetadataRootHeadersItem' => 'tree',
        'MarkupCarve\Carve\Ast\Value\MetadataValue' => 'tree',
        'MarkupCarve\Carve\Ast\Value\MetadataValueBlocks' => 'tree',
        'MarkupCarve\Carve\Ast\Value\MetadataValueBoolean' => 'tree',
        'MarkupCarve\Carve\Ast\Value\MetadataValueInlines' => 'tree',
        'MarkupCarve\Carve\Ast\Value\MetadataValueList' => 'tree',
        'MarkupCarve\Carve\Ast\Value\MetadataValueMap' => 'tree',
        'MarkupCarve\Carve\Ast\Value\MetadataValueMapValue' => 'tree',
        'MarkupCarve\Carve\Ast\Value\MetadataValueNumber' => 'tree',
        'MarkupCarve\Carve\Ast\Value\MetadataValueString' => 'tree',
        'MarkupCarve\Carve\Ast\Value\NodeData' => 'tree',
        'MarkupCarve\Carve\Ast\Value\NodeSlots' => 'tree',
        'MarkupCarve\Carve\Ast\Value\Position' => 'tree',
        'MarkupCarve\Carve\Ast\Value\SnippetDefinitionAttrs' => 'tree',
        'MarkupCarve\Carve\LintResult' => 'result',
        'MarkupCarve\Carve\PreparedLint' => 'result',
        'MarkupCarve\Carve\Options' => 'entry',
        'MarkupCarve\Carve\Option\Adapter' => 'entry',
        'MarkupCarve\Carve\Option\CodeBlockRenderer' => 'entry',
        'MarkupCarve\Carve\Option\HeadingIds' => 'entry',
        'MarkupCarve\Carve\Option\ImportFormat' => 'entry',
        'MarkupCarve\Carve\Option\Includes' => 'entry',
        'MarkupCarve\Carve\Option\Labels' => 'entry',
        'MarkupCarve\Carve\Option\OptionDefault' => 'entry',
        'MarkupCarve\Carve\Option\PhpImport' => 'entry',
        'MarkupCarve\Carve\Option\PhpRender' => 'entry',
        'MarkupCarve\Carve\Preservation\TablePreservationOptions' => 'entry',
        'MarkupCarve\Carve\Option\Platform' => 'entry',
        'MarkupCarve\Carve\Option\RenderMode' => 'entry',
        'MarkupCarve\Carve\Option\RenderProfile' => 'entry',
        'MarkupCarve\Carve\Option\Renderers' => 'entry',
        'MarkupCarve\Carve\Option\LintRule' => 'entry',
        'MarkupCarve\Carve\Option\RuleState' => 'entry',
        'MarkupCarve\Carve\Option\RuleSetting' => 'entry',
        'MarkupCarve\Carve\Option\Rules' => 'entry',
        'MarkupCarve\Carve\Option\Social' => 'entry',
        'MarkupCarve\Carve\Option\SocialKind' => 'entry',
        'MarkupCarve\Carve\Option\SocialRequest' => 'entry',
        'MarkupCarve\Carve\Option\SocialResolver' => 'entry',
        'MarkupCarve\Carve\Option\SoftBreak' => 'entry',
        'MarkupCarve\Carve\Option\StandardRenderer' => 'entry',
        'MarkupCarve\Carve\Option\UrlPolicy' => 'entry',
        'MarkupCarve\Carve\ParseResult' => 'result',
        'MarkupCarve\Carve\RenderResult' => 'result',
        'MarkupCarve\Carve\LayoutResult' => 'result',
        'MarkupCarve\Carve\RenderView' => 'result',
        'MarkupCarve\Carve\PreparedLint' => 'result',
        'MarkupCarve\Carve\Writer\WriteResult' => 'result',
        'MarkupCarve\Carve\Import\ImportResult' => 'result',
        'MarkupCarve\Carve\Ast\EditorSession' => 'editor',
        'MarkupCarve\Carve\Ast\EditorChange' => 'editor',
        'MarkupCarve\Carve\Ast\EditorSnapshot' => 'editor',
        'MarkupCarve\Carve\Ast\EditorNode' => 'editor',
        'MarkupCarve\Carve\Ast\EditorToken' => 'editor',
        'MarkupCarve\Carve\Ast\EditorTokenRole' => 'editor',
        'MarkupCarve\Carve\Diagnostics\Diagnostic' => 'result',
        'MarkupCarve\Carve\Diagnostics\DiagnosticCode' => 'result',
        'MarkupCarve\Carve\Diagnostics\RecordCode' => 'result',
        'MarkupCarve\Carve\Diagnostics\Severity' => 'result',
        'MarkupCarve\Carve\Diagnostics\Channel' => 'result',
        'MarkupCarve\Carve\Diagnostics\Fidelity' => 'result',
        'MarkupCarve\Carve\Diagnostics\Confidence' => 'result',
        'MarkupCarve\Carve\Diagnostics\IncludeSite' => 'result',
        'MarkupCarve\Carve\Diagnostics\ByteRange' => 'result',
        'MarkupCarve\Carve\SourcePosition' => 'result',
        'MarkupCarve\Carve\Include\RegionError' => 'result',
        'MarkupCarve\Carve\Include\IncludeRegion' => 'result',
        'MarkupCarve\Carve\Include\IncludeDependency' => 'result',
        'MarkupCarve\Carve\Ast\TableGridRow' => 'result',
        'MarkupCarve\Carve\Json\MigrationResult' => 'result',
        'MarkupCarve\Carve\Json\PatchOperation' => 'result',
        'MarkupCarve\Carve\Json\PatchOp' => 'result',
        'MarkupCarve\Carve\Json\PatchValue' => 'result',
        'MarkupCarve\Carve\Json\PatchOperationReader' => 'result',
        'MarkupCarve\Carve\Json\AnnotationRangesReader' => 'tree',
        'MarkupCarve\Carve\Json\AnnotationRanges' => 'tree',
        'MarkupCarve\Carve\Json\AnnotationRange' => 'tree',
        'MarkupCarve\Carve\Json\AnnotationEndpoint' => 'tree',
        'MarkupCarve\Carve\Layout\Layout' => 'result',
        'MarkupCarve\Carve\Layout\LayoutReader' => 'result',
        'MarkupCarve\Carve\Layout\LayoutNode' => 'result',
        'MarkupCarve\Carve\Layout\LayoutWrap' => 'result',
        'MarkupCarve\Carve\Layout\OptionSpelling' => 'result',
        'MarkupCarve\Carve\Layout\LazyComment' => 'result',
        'MarkupCarve\Carve\Layout\LayoutEncoding' => 'result',
        'MarkupCarve\Carve\Layout\LineEndings' => 'result',
        'MarkupCarve\Carve\Layout\SourceFormat' => 'result',
        'MarkupCarve\Carve\Layout\ContinuationStyle' => 'result',
        'MarkupCarve\Carve\Layout\Attachment' => 'result',
        'MarkupCarve\Carve\CarveException' => 'error',
        'MarkupCarve\Carve\CarveOptionError' => 'error',
        'MarkupCarve\Carve\OptionErrorReason' => 'error',
        'MarkupCarve\Carve\CarveInputError' => 'error',
        'MarkupCarve\Carve\CarveRenderError' => 'error',
        'MarkupCarve\Carve\Ast\CarveNodeError' => 'error',
        'MarkupCarve\Carve\Writer\CarveWriteError' => 'error',
        'MarkupCarve\Carve\Json\CarveTreeError' => 'error',
        'MarkupCarve\Carve\Json\TreeErrorReason' => 'error',
        'MarkupCarve\Carve\Json\CarvePatchError' => 'error',
        'MarkupCarve\Carve\Json\PatchErrorReason' => 'error',
        'MarkupCarve\Carve\Merge\MergeResult' => 'result',
        'MarkupCarve\Carve\Merge\MergeConflict' => 'result',
        'MarkupCarve\Carve\Merge\MergeStatus' => 'result',
        'MarkupCarve\Carve\Merge\ConflictReason' => 'result',
        'MarkupCarve\Carve\Merge\CarveMergeError' => 'error',
        'MarkupCarve\Carve\Merge\MergeErrorReason' => 'error',
        'MarkupCarve\Carve\SourcePatch\SourceSnapshot' => 'result',
        'MarkupCarve\Carve\SourcePatch\SourcePatch' => 'result',
        'MarkupCarve\Carve\SourcePatch\SourcePatchReader' => 'result',
        'MarkupCarve\Carve\SourcePatch\SourceEdit' => 'result',
        'MarkupCarve\Carve\SourcePatch\SourcePatchResult' => 'result',
        'MarkupCarve\Carve\SourcePatch\SourcePatchStatus' => 'result',
        'MarkupCarve\Carve\Preservation\TablePreservationReport' => 'result',
        'MarkupCarve\Carve\Preservation\TablePreservationOutput' => 'result',
        'MarkupCarve\Carve\Preservation\TableFinding' => 'result',
        'MarkupCarve\Carve\Preservation\TableTarget' => 'result',
        'MarkupCarve\Carve\Preservation\TableField' => 'result',
        'MarkupCarve\Carve\Preservation\TableReason' => 'result',
        'MarkupCarve\Carve\SourcePatch\SourcePatchDiagnostic' => 'result',
        'MarkupCarve\Carve\ReversiblePatch\ReversibleTreePatch' => 'result',
        'MarkupCarve\Carve\ReversiblePatch\ReversibleTreePatchReader' => 'result',
        'MarkupCarve\Carve\ReversiblePatch\PatchDirection' => 'result',
        'MarkupCarve\Carve\ReversiblePatch\TreeChange' => 'result',
        'MarkupCarve\Carve\ReversiblePatch\TreeChangeKind' => 'result',
        'MarkupCarve\Carve\ReversiblePatch\ReversiblePatchReason' => 'result',
        'MarkupCarve\Carve\ReversiblePatch\CarveReversiblePatchError' => 'error',
        'MarkupCarve\Carve\SourcePatch\CarveSourcePatchError' => 'error',
        'MarkupCarve\Carve\SourcePatch\SourcePatchErrorReason' => 'error',
        'MarkupCarve\Carve\Preservation\CarvePreservationError' => 'error',
        'MarkupCarve\Carve\Layout\CarveLayoutError' => 'error',
        'MarkupCarve\Carve\Layout\LayoutErrorReason' => 'error',
        'MarkupCarve\Carve\Import\ImportInputError' => 'error',
        'MarkupCarve\Carve\Import\ImportLimitError' => 'error',
        'MarkupCarve\Carve\Import\ImportInputReason' => 'error',
        'MarkupCarve\Carve\Import\ImportLimitOption' => 'error',
        'MarkupCarve\Carve\Ast\EditorChangeError' => 'error',
        'MarkupCarve\Carve\Include\IncludeResolver' => 'includes',
        'MarkupCarve\Carve\Include\IncludeRequest' => 'includes',
        'MarkupCarve\Carve\Include\IncludeResponse' => 'includes',
        'MarkupCarve\Carve\Include\IncludeFailure' => 'includes',
        'MarkupCarve\Carve\Include\FileResolver' => 'includes',
        'MarkupCarve\Carve\Output\OutputWriter' => 'output',
        'MarkupCarve\Carve\Output\WriterRegistry' => 'output',
        'MarkupCarve\Carve\Output\HtmlWriter' => 'output',
        'MarkupCarve\Carve\Output\CarveWriter' => 'output',
        'MarkupCarve\Carve\Export\MarkdownExporter' => 'export',
        'MarkupCarve\Carve\Export\PlainTextExporter' => 'export',
        'MarkupCarve\Carve\Export\AnsiExporter' => 'export',
        'MarkupCarve\Carve\Export\ExportResult' => 'export',
        'MarkupCarve\Carve\Export\CarveExportError' => 'export',
        'MarkupCarve\Carve\Export\ExportLossCode' => 'export',
        'MarkupCarve\Carve\ProseMirror\IgnoredAttribute' => 'editor',
        'MarkupCarve\Carve\ProseMirror\MappingEntry' => 'editor',
        'MarkupCarve\Carve\ProseMirror\Placement' => 'editor',
        'MarkupCarve\Carve\Export\FenceMarker' => 'export',
        'MarkupCarve\Carve\ProseMirror\ProseMirrorTree' => 'editor',
        'MarkupCarve\Carve\ProseMirror\ProseMirrorRenderer' => 'editor',
        'MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve' => 'editor',
        'MarkupCarve\Carve\Extension\ExtensionProvider' => 'extension',
        'MarkupCarve\Carve\Extension\ExtensionDefinition' => 'extension',
        'MarkupCarve\Carve\Extension\Claim' => 'extension',
        'MarkupCarve\Carve\Extension\ClaimName' => 'extension',
        'MarkupCarve\Carve\Extension\ClaimTransform' => 'extension',
        'MarkupCarve\Carve\Extension\NodeExporter' => 'extension',
        'MarkupCarve\Carve\Extension\NodeRenderer' => 'extension',
        'MarkupCarve\Carve\Extension\RenderHost' => 'extension',
        'MarkupCarve\Carve\Extension\AttributeMode' => 'extension',
        'MarkupCarve\Carve\Extension\TrustedRawRenderer' => 'extension',
        'MarkupCarve\Carve\Extension\QuoteGlyphs' => 'extension',
        'MarkupCarve\Carve\Extension\SemanticKey' => 'extension',
        'MarkupCarve\Carve\Extension\CitationMode' => 'extension',
        'MarkupCarve\Carve\Extension\FenceContent' => 'extension',
        'MarkupCarve\Carve\Extension\Output\OutputNode' => 'extension',
        'MarkupCarve\Carve\Extension\Output\Element' => 'extension',
        'MarkupCarve\Carve\Extension\Output\Attribute' => 'extension',
        'MarkupCarve\Carve\Extension\Output\Text' => 'extension',
        'MarkupCarve\Carve\Extension\Output\Fragment' => 'extension',
        'MarkupCarve\Carve\Extension\Output\Content' => 'extension',
        'MarkupCarve\Carve\Extension\Output\Raw' => 'extension',
        'MarkupCarve\Carve\Extension\Matcher' => 'extension',
        'MarkupCarve\Carve\Extension\ParentSlot' => 'extension',
        'MarkupCarve\Carve\Extension\TabsMode' => 'extension',
        'MarkupCarve\Carve\Extension\TableDisplay' => 'extension',
        'MarkupCarve\Carve\Extension\TocListType' => 'extension',
        'MarkupCarve\Carve\Extension\TocPosition' => 'extension',
        'MarkupCarve\Carve\Extension\CrossReference' => 'extension',
        'MarkupCarve\Carve\Extension\SwatchPosition' => 'extension',
        'MarkupCarve\Carve\Extension\SwatchShape' => 'extension',
        'MarkupCarve\Carve\Extension\Tabs' => 'extension',
        'MarkupCarve\Carve\Extension\DocumentTransform' => 'extension',
        'MarkupCarve\Carve\Extension\ViewTransform' => 'extension',
        'MarkupCarve\Carve\Extension\Bundle' => 'extension',
        'MarkupCarve\Carve\Extension\FencedRender' => 'extension',
        'MarkupCarve\Carve\Extension\MathBlock' => 'extension',
        'MarkupCarve\Carve\Extension\CodeGroup' => 'extension',
        'MarkupCarve\Carve\Extension\CodeCallouts' => 'extension',
        'MarkupCarve\Carve\Extension\DefaultAttributes' => 'extension',
        'MarkupCarve\Carve\Extension\Details' => 'extension',
        'MarkupCarve\Carve\Extension\Spoiler' => 'extension',
        'MarkupCarve\Carve\Extension\ListTable' => 'extension',
        'MarkupCarve\Carve\Extension\TableChart' => 'extension',
        'MarkupCarve\Carve\Extension\ColorSwatch' => 'extension',
        'MarkupCarve\Carve\Extension\SemanticSpan' => 'extension',
        'MarkupCarve\Carve\Extension\Wikilinks' => 'extension',
        'MarkupCarve\Carve\Extension\SmartQuotes' => 'extension',
        'MarkupCarve\Carve\Extension\Transforms' => 'extension',
        'MarkupCarve\Carve\Extension\Glossary' => 'extension',
        'MarkupCarve\Carve\Extension\IndexTerms' => 'extension',
        'MarkupCarve\Carve\Extension\Citations' => 'extension',
        'MarkupCarve\Carve\Extension\Navigation' => 'extension',
        'MarkupCarve\Carve\Extension\SvgSanitizer' => 'extension',
        'MarkupCarve\Carve\Extension\SvgSanitizeOptions' => 'extension',
        'MarkupCarve\Carve\Extension\SvgSanitizeResult' => 'extension',
        'MarkupCarve\Carve\Extension\Name' => 'extension',
        'MarkupCarve\Carve\Export\ExportHost' => 'extension',
        'MarkupCarve\Carve\Export\ExportTarget' => 'extension',
        'MarkupCarve\Carve\Extension\ImgFence' => 'extension',
    ];

    /**
     * The public class names; PHPStan reads a constant array this long as plain strings.
     *
     * @throws \LogicException For a name that is no class, interface or enum.
     *
     * @return list<class-string>
     */
    public static function classNames(): array
    {
        $out = [];
        foreach (array_keys(self::CLASSES) as $name) {
            if (!class_exists($name) && !interface_exists($name) && !enum_exists($name)) {
                throw new LogicException('The public surface names a missing class: ' . $name);
            }
            $out[] = $name;
        }

        return $out;
    }

    /**
     * @var array<string, string>
     */
    private const SECTIONS = [
        'entry' => 'Entry',
        'tree' => 'Tree',
        'result' => 'Results',
        'error' => 'Errors',
        'includes' => 'Includes',
        'output' => 'Output writers',
        'export' => 'Exports',
        'editor' => 'Editor APIs',
        'extension' => 'Extensions',
    ];

    /**
     * @param \ReflectionClass<object> $class
     *
     * @return array<\ReflectionMethod>
     */
    public static function methods(ReflectionClass $class): array
    {
        $methods = array_filter(
            $class->getMethods(ReflectionMethod::IS_PUBLIC),
            static fn (ReflectionMethod $m): bool => $m->getDeclaringClass()->getName() === $class->getName()
                && !str_starts_with($m->getName(), '__')
                && !str_contains($m->getDocComment() ?: '', '@internal'),
        );
        usort($methods, static fn (ReflectionMethod $a, ReflectionMethod $b): int => $a->getStartLine() <=> $b->getStartLine());

        return $methods;
    }

    public static function signature(ReflectionMethod $method): string
    {
        $params = array_map(self::param(...), $method->getParameters());
        $return = $method->getReturnType();

        $text = ($method->isStatic() ? 'static ' : '') . $method->getName() . '(' . implode(', ', $params) . ')'
            . ($return === null ? '' : ': ' . self::type($return));

        // Reflection prints `self` on PHP 8.2 and the class from 8.3 on; the reference names the class.
        return (string)preg_replace('~\bself\b~', $method->getDeclaringClass()->getShortName(), $text);
    }

    /**
     * Every class name a public signature names, for the check that nothing internal leaks.
     *
     * @return array<string>
     */
    public static function referencedClasses(): array
    {
        $out = [];
        foreach (array_keys(self::CLASSES) as $name) {
            foreach (self::methods(new ReflectionClass($name)) as $method) {
                $types = array_map(static fn (ReflectionParameter $p): ?ReflectionType => $p->getType(), $method->getParameters());
                $types[] = $method->getReturnType();
                foreach ($types as $type) {
                    foreach ($type instanceof ReflectionUnionType ? $type->getTypes() : [$type] as $part) {
                        $builtin = !$part instanceof ReflectionNamedType || $part->isBuiltin();
                        if (!$builtin && !in_array($part->getName(), ['self', 'static'], true)) {
                            $out[$part->getName()] = true;
                        }
                    }
                }
            }
        }

        return array_keys($out);
    }

    public static function reference(): string
    {
        $out = "# Carve 0.2 PHP API reference\n\n"
            . "Generated by `php scripts/api-reference.php` from the public classes in\n"
            . "`tests/PublicApi/PublicSurface.php`; do not edit by hand. Every other class under `MarkupCarve\\Carve` is\n"
            . "internal. Classes under \"Extensions\" follow the extension host of the specification, frozen as of 0.2.1.\n"
            . "See [the guide](README.md) for examples and [the migration guide](migration.md) for 0.2.0 calls.\n";
        foreach (self::SECTIONS as $role => $title) {
            $out .= "\n## " . $title . "\n";
            foreach (self::CLASSES as $name => $classRole) {
                if ($classRole !== $role) {
                    continue;
                }
                $class = new ReflectionClass($name);
                $kind = $class->isInterface() ? 'interface' : ($class->isEnum() ? 'enum' : 'class');
                $out .= "\n### `" . $name . "`\n\n" . rtrim(ucfirst($kind) . '. ' . self::summary($class->getDocComment())) . "\n";
                $methods = self::methods($class);
                $props = array_filter(
                    $class->getProperties(ReflectionProperty::IS_PUBLIC),
                    static fn (ReflectionProperty $p): bool => $p->getDeclaringClass()->getName() === $name && !$p->isStatic(),
                );
                if ($props !== [] && $role !== 'tree' && $role !== 'extension') {
                    $out .= "\nFields: " . implode(', ', array_map(
                        static fn (ReflectionProperty $p): string => '`'
                            . ($p->getType() === null ? '' : self::type($p->getType()) . ' ') . '$' . $p->getName() . '`',
                        $props,
                    )) . ".\n";
                }
                if ($methods === []) {
                    continue;
                }
                $out .= "\n";
                foreach ($methods as $method) {
                    $summary = self::summary($method->getDocComment());
                    $out .= '- `' . self::signature($method) . '`' . ($summary === '' ? '' : ': ' . $summary) . "\n";
                }
            }
        }

        return $out;
    }

    private static function param(ReflectionParameter $p): string
    {
        $type = $p->getType();
        $text = ($type === null ? '' : self::type($type) . ' ') . ($p->isVariadic() ? '...' : '') . '$' . $p->getName();
        if ($p->isDefaultValueAvailable()) {
            $default = $p->getDefaultValue();
            $text .= ' = ' . match (true) {
                $default === null => 'null',
                $default === [] => '[]',
                is_bool($default) => $default ? 'true' : 'false',
                default => var_export($default, true),
            };
        }

        return $text;
    }

    private static function type(ReflectionType $type): string
    {
        $text = (string)$type;

        return (string)preg_replace('~(?:[A-Za-z0-9_]+\\\\)+([A-Za-z0-9_]+)~', '$1', $text);
    }

    private static function summary(string|false $doc): string
    {
        if ($doc === false) {
            return '';
        }
        $lines = [];
        foreach (explode("\n", $doc) as $line) {
            $line = trim(preg_replace('~^\s*/?\*+/?~', '', $line) ?? '');
            if ($line === '' && $lines !== []) {
                break;
            }
            if ($line === '' || str_starts_with($line, '@')) {
                if (str_starts_with($line, '@')) {
                    break;
                }

                continue;
            }
            $lines[] = $line;
        }

        return implode(' ', $lines);
    }
}
