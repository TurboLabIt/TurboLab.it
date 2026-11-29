<?php

declare(strict_types=1);

use Rector\CodeQuality\Rector\Attribute\SortAttributeNamedArgsRector;
use Rector\CodeQuality\Rector\Class_\ConvertStaticToSelfRector;
use Rector\CodeQuality\Rector\ClassMethod\LocallyCalledStaticMethodToNonStaticRector;
use Rector\CodeQuality\Rector\Concat\DirnameDirConcatStringToDirectStringPathRector;
use Rector\CodeQuality\Rector\Empty_\SimplifyEmptyCheckOnEmptyArrayRector;
use Rector\CodeQuality\Rector\If_\ExplicitNullableObjectInstanceRector;
use Rector\CodeQuality\Rector\If_\SimplifyIfReturnBoolRector;
use Rector\CodeQuality\Rector\Include_\AbsolutizeRequireAndIncludePathRector;
use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\Block\ReplaceBlockToItsStmtsRector;
use Rector\DeadCode\Rector\Cast\RecastingRemovalRector;
use Rector\Doctrine\Bundle230\Rector\Class_\AddAnnotationToRepositoryRector;
use Rector\EarlyReturn\Rector\If_\ChangeIfElseValueAssignToEarlyReturnRector;
use Rector\Php70\Rector\Variable\WrapVariableVariableNameInCurlyBracesRector;
use Rector\Php73\Rector\FuncCall\StringifyStrNeedlesRector;
use Rector\PHPUnit\CodeQuality\Rector\Class_\YieldDataProviderRector;
use Rector\PHPUnit\CodeQuality\Rector\ClassMethod\AddInstanceofAssertForNullableArgumentRector;
use Rector\PHPUnit\CodeQuality\Rector\ClassMethod\AddInstanceofAssertForNullableInstanceRector;
use Rector\PHPUnit\CodeQuality\Rector\ClassMethod\DataProviderArrayItemsNewLinedRector;
use Rector\PHPUnit\CodeQuality\Rector\ClassMethod\NoSetupWithParentCallOverrideRector;
use Rector\PHPUnit\CodeQuality\Rector\MethodCall\AssertEmptyNullableObjectToAssertInstanceofRector;
use Rector\PHPUnit\CodeQuality\Rector\MethodCall\StringCastAssertStringContainsStringRector;
use Rector\PHPUnit\CodeQuality\Rector\StmtsAwareInterface\DeclareStrictTypesTestsRector;
use Rector\Privatization\Rector\Class_\FinalizeTestCaseClassRector;
use Rector\Renaming\Rector\MethodCall\RenameMethodRector;
use Rector\Symfony\CodeQuality\Rector\BinaryOp\ResponseStatusCodeRector;
use Rector\Symfony\CodeQuality\Rector\Class_\EventListenerToEventSubscriberRector;
use Rector\Symfony\CodeQuality\Rector\MethodCall\AssertSameResponseCodeWithDebugContentsRector;
use Rector\Symfony\CodeQuality\Rector\MethodCall\StringCastDebugResponseRector;
use Rector\TypeDeclaration\Rector\ArrowFunction\AddArrowFunctionReturnTypeRector;
use Rector\TypeDeclaration\Rector\Closure\AddClosureVoidReturnTypeWhereNoReturnRector;
use Rector\TypeDeclaration\Rector\Closure\ClosureReturnTypeRector;
use Rector\TypeDeclaration\Rector\FuncCall\AddArrayFunctionClosureParamTypeRector;
use Rector\TypeDeclaration\Rector\FuncCall\AddArrowFunctionParamArrayWhereDimFetchRector;
use Rector\TypeDeclaration\Rector\FunctionLike\AddClosureParamTypeForArrayMapRector;
use Rector\TypeDeclaration\Rector\StmtsAwareInterface\SafeDeclareStrictTypesRector;

// php vendor/bin/rector process --dry-run   (the test runner strips +x from vendor/bin)
// a rule's output is reprinted in Rector's style: a return type it adds reads "): Type", a class it adds is fully
// qualified, so fix those by hand to "() : Type" and an import
return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/config',
        __DIR__ . '/public',
        __DIR__ . '/src',
        __DIR__ . '/tests',
    ])
    ->withSkip([
        // third-party: phpBB and its extensions
        __DIR__ . '/public/forum',
        __DIR__ . '/src/Forum',
        // written by Symfony (recipes, the config reference): `composer recipes:update` would fight any change
        __DIR__ . '/config/bundles.php',
        __DIR__ . '/config/preload.php',
        __DIR__ . '/config/reference.php',
        __DIR__ . '/public/index.php',

        // against the house style
        ConvertStaticToSelfRector::class,                       // static:: everywhere, final classes included
        FinalizeTestCaseClassRector::class,                     // no final classes
        SimplifyEmptyCheckOnEmptyArrayRector::class,            // empty() is the house idiom
        ExplicitNullableObjectInstanceRector::class,            // same, and it writes fully qualified class names
        YieldDataProviderRector::class,                         // providers return aligned arrays
        DataProviderArrayItemsNewLinedRector::class,
        SortAttributeNamedArgsRector::class,                    // reorders named arguments: churn
        ReplaceBlockToItsStmtsRector::class,                    // flattens the { } of switch cases into one-liners
        SimplifyIfReturnBoolRector::class,
        ChangeIfElseValueAssignToEarlyReturnRector::class,
        LocallyCalledStaticMethodToNonStaticRector::class,
        WrapVariableVariableNameInCurlyBracesRector::class,
        // types on closures and arrow functions: noise, written as "): Type" with fully qualified names
        AddArrowFunctionReturnTypeRector::class,
        ClosureReturnTypeRector::class,
        AddClosureVoidReturnTypeWhereNoReturnRector::class,
        AddArrayFunctionClosureParamTypeRector::class,
        AddArrowFunctionParamArrayWhereDimFetchRector::class,
        AddClosureParamTypeForArrayMapRector::class,
        // casts and asserts added only for static analysis
        StringCastAssertStringContainsStringRector::class,
        StringCastDebugResponseRector::class,
        AssertSameResponseCodeWithDebugContentsRector::class,
        StringifyStrNeedlesRector::class,
        RecastingRemovalRector::class,                          // the casts it removes are deliberate
        AddInstanceofAssertForNullableArgumentRector::class,
        AddInstanceofAssertForNullableInstanceRector::class,
        AssertEmptyNullableObjectToAssertInstanceofRector::class,
        ResponseStatusCodeRector::class,
        // the project has no declare(strict_types=1): a decision for the whole codebase, not for the files Rector can prove
        SafeDeclareStrictTypesRector::class,
        DeclareStrictTypesTestsRector::class,
        // strips #[\Override] from setUp()/tearDown(), which PHPStan requires (checkMissingOverrideMethodAttribute)
        NoSetupWithParentCallOverrideRector::class,
        // adds the maker's @extends ServiceEntityRepository<Entity> docblock: generics only PHPStan reads (missingType.generics is off)
        AddAnnotationToRepositoryRector::class,
        // wrong here
        AbsolutizeRequireAndIncludePathRector::class,           // tests/bootstrap.php resolves its paths from the project root
        DirnameDirConcatStringToDirectStringPathRector::class,
        EventListenerToEventSubscriberRector::class,            // back to EventSubscriberInterface: #[AsEventListener] is the newer way
        // Symfony's UserInterface::getUsername() rename hits the entity's own getUsername() (phpBB's username)
        RenameMethodRector::class => [__DIR__ . '/src/Service/User.php'],
    ])
    ->withCache(__DIR__ . '/var/cache/rector')
    ->withPhpSets()
    ->withComposerBased(twig: true, doctrine: true, phpunit: true, symfony: true)
    ->withPreparedSets(
        deadCode: true,
        codeQuality: true,
        typeDeclarations: true,
        phpunitCodeQuality: true,
        doctrineCodeQuality: true,
        symfonyCodeQuality: true,
        symfonyConfigs: true,
    )
    ->withImportNames(importNames: false, importDocBlockNames: false, importShortClasses: false, removeUnusedImports: true);
