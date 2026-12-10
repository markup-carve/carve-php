<?php

declare(strict_types=1);

/**
 * The public names of the generated value classes, keyed by the name the generator derives from the schema path.
 * A schema change that moves a record changes the derived key, not the public class: map the new key to the old
 * name. An unmapped record fails the generator until it gets a name.
 */
final class ApiValueNames
{
    private const MAP = [
        'Attributes' => 'Attributes',
        'BlockExtensionPayloadItem' => 'BlockExtensionPayloadItem',
        'BlockExtensionSource' => 'BlockExtensionSource',
        'CarveAnnotation' => 'CarveAnnotation',
        'CarveSource' => 'CarveSource',
        'CarveSourceImporter' => 'CarveSourceImporter',
        'CarveSourceLocator' => 'CarveSourceLocator',
        'CarveStyleNode' => 'CarveStyleNode',
        'CarveStyleRoot' => 'CarveStyleRoot',
        'CarveStyleRootNamedStyles' => 'CarveStyleRootNamedStyles',
        'CarveStyleRootNamedStylesItem' => 'CarveStyleRootNamedStylesItem',
        'CarveStyleRootPage' => 'CarveStyleRootPage',
        'CarveStyleRootPageMarginsPt' => 'CarveStyleRootPageMarginsPt',
        'CitationLocator' => 'CitationLocator',
        'DataValue' => 'DataValue',
        'DocumentData' => 'DocumentData',
        'DocumentExtensionsItem' => 'DocumentExtensionsItem',
        'DocumentResourcesItem' => 'DocumentResourcesItem',
        'IncludeNodeOptions' => 'IncludeNodeOptions',
        'InlineExtensionPayloadItem' => 'InlineExtensionPayloadItem',
        'InlineExtensionSource' => 'InlineExtensionSource',
        'JsonValue' => 'JsonValue',
        'ListItemTask' => 'ListItemTask',
        'ListNodeMarker' => 'ListNodeMarker',
        'ListNodeMarkerBullet' => 'ListNodeMarkerBullet',
        'ListNodeMarkerOrdered' => 'ListNodeMarkerOrdered',
        'ListValidator' => 'ListValidator',
        'Metadata' => 'Metadata',
        'MetadataBibliography' => 'MetadataBibliography',
        'MetadataRoot' => 'MetadataRoot',
        'MetadataRootBibliography' => 'MetadataRootBibliography',
        'MetadataRootFields' => 'MetadataRootFields',
        'MetadataRootFootersItem' => 'MetadataRootFootersItem',
        'MetadataRootHeadersItem' => 'MetadataRootHeadersItem',
        'MetadataValue' => 'MetadataValue',
        'MetadataValueBlocks' => 'MetadataValueBlocks',
        'MetadataValueBoolean' => 'MetadataValueBoolean',
        'MetadataValueInlines' => 'MetadataValueInlines',
        'MetadataValueList' => 'MetadataValueList',
        'MetadataValueMap' => 'MetadataValueMap',
        'MetadataValueMapValue' => 'MetadataValueMapValue',
        'MetadataValueNumber' => 'MetadataValueNumber',
        'MetadataValueString' => 'MetadataValueString',
        'NodeData' => 'NodeData',
        'NodeSlots' => 'NodeSlots',
        'Position' => 'Position',
        'SnippetDefinitionAttrs' => 'SnippetDefinitionAttrs',
    ];

    public static function of(string $derived): string
    {
        return self::MAP[$derived]
            ?? throw new RuntimeException("Value record $derived has no pinned class name; add it to ApiValueNames::MAP");
    }
}
