<?php
// Reflection dump used to compare the hand-written stub with the extension.
// Included both in-process (extension loaded) and in a child `php -n` that
// requires php/ownership.php.stub.php instead.
declare(strict_types=1);

const OWNERSHIP_CLASSES = [
    'Ownership\OwnedVec', 'Ownership\VecReadLease', 'Ownership\VecWriteLease',
    'Ownership\OwnershipException', 'Ownership\MovedValueException',
    'Ownership\BorrowConflictException', 'Ownership\ReleasedLeaseException',
    'Ownership\OwnerDroppedException', 'Ownership\LimitExceededException',
    'Ownership\InternalStateException',
];

function api_dump(): array
{
    $out = [];
    foreach (OWNERSHIP_CLASSES as $name) {
        if (!class_exists($name, false)) {
            $out[$name] = 'MISSING';
            continue;
        }
        $rc = new ReflectionClass($name);
        $methods = [];
        foreach ($rc->getMethods() as $m) {
            if ($m->getDeclaringClass()->getName() !== $name) {
                continue;
            }
            $params = [];
            foreach ($m->getParameters() as $p) {
                $params[] = [$p->getName(), (string) $p->getType(), $p->isOptional(), $p->isPassedByReference()];
            }
            $vis = $m->isPrivate() ? 'private' : ($m->isProtected() ? 'protected' : 'public');
            $methods[$m->getName()] = [
                'vis' => $vis,
                'static' => $m->isStatic(),
                'params' => $params,
                'return' => $m->hasReturnType() ? (string) $m->getReturnType() : null,
            ];
        }
        ksort($methods);
        $props = array_map(fn ($p) => $p->getName(), array_filter(
            $rc->getProperties(), fn ($p) => $p->getDeclaringClass()->getName() === $name));
        $out[$name] = [
            'final' => $rc->isFinal(),
            'abstract' => $rc->isAbstract(),
            'parent' => $rc->getParentClass() ? $rc->getParentClass()->getName() : null,
            'methods' => $methods,
            'props' => array_values($props),
        ];
    }
    return $out;
}

if (($argv[1] ?? '') === '--stub') {
    require $argv[2];
    echo json_encode(api_dump(), JSON_PRETTY_PRINT);
}
