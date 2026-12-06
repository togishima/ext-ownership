# Design Doc: PHP Ownership Extension

- Status: Proposed / pre-PoC
- Date: 2026-12-06
- Working name: `ext-ownership` (PHP namespace: `Ownership`)
- Target: PHP 8.4/8.5, Rust stable, Linux x86_64 NTS first
- Intended audience: implementation agents and maintainers

## 1. Executive summary

PHP の既存エコシステムを維持したまま、必要な箇所にだけ Rust-inspired ownership / borrowing を導入するネイティブ拡張を開発する。

第一段階では Rust が所有するデータを PHP の opaque handle から操作し、明示的な所有権移動、共有借用、排他的可変借用、無効なハンドルの拒否を保証する。PHP の通常の代入・参照・GC の意味論は変更しない。第二段階以降でデータ型、実用ユースケース、PHPStan による実行前検出を拡張する。任意の PHP オブジェクトへの適用や VM opcode の介入は独立した研究課題とする。

Rust で書くこと自体は目的ではない。借用のたびに全データを複製せず、既存 PHP コードから安全な操作権限を明示できること、その保証とコストを測定可能にすることが目的である。

## 2. 背景・課題

発端は uzuraming 氏の「RustでLaravel作んな、PHPで所有権作んぞ」[1]。純 PHP の `Owned` は move 後の利用や借用競合を実行時に拒否する。配列に残る参照を切るための再帰的コピー、コールバック終了時の後処理、任意のオブジェクトが保持する可変状態の制御などには限界がある。

PHP では `$b = $a` はオブジェクト識別子のコピーであり、通常は同一オブジェクトへの複数のハンドルが存在する [2]。配列には copy-on-write があるため、PHP 配列より速いという主張は計測なしには成立しない。また Rust のコンパイル時 lifetime は PHP の実行時ハンドルに引き継げない [3]。

したがって本プロジェクトでは「PHP 変数の一意性」ではなく「管理対象データの操作能力（capability）の一意性・排他性」を保証する。

## 3. Goals / Non-goals

### Goals

1. 明示的な move で旧所有ハンドルとその全 PHP エイリアスを無効化する。
2. 同一データに対して複数の不変借用、または単一の可変借用だけを許す。
3. release 済み・所有者消滅済みの借用ハンドルは、別変数やクロージャに持ち出しても操作不能とする。
4. move / acquire / release はデータサイズに依存しない O(1) とし、全データをコピーしない。
5. FFI を通じて Rust データへの生ポインタ、可変 PHP 参照、長寿命の Rust 参照を公開しない。
6. 既存アプリケーションへの段階的導入、IDE 補完、CI での検証を可能にする。
7. パフォーマンス、安全性、互換性の実測結果を公開する。

### Non-goals (v0)

- PHP のコンパイル時メモリ安全性や Rust と同等の borrow checker を提供すること。
- `$b = $a` を暗黙の move に変更すること、変数ごとの一意所有を保証すること。
- 任意の PHP object / resource / closure / zval を所有すること、深い不変性を一般の PHP オブジェクトに保証すること。
- PHP GC や reference counting の置き換え、並列実行、スレッド間・リクエスト間でのハンドル共有。
- Zend VM opcode hook、PHP 本体の fork、JIT の改変。
- Laravel 専用機能、トランザクションのロールバック、線形型（必ず一度消費される型）の保証。
- PHP の通常配列を無条件に高速化すること。

## 4. MVP の公開 API

最初の対象を `OwnedVec`（64-bit PHP の `list<int>`）に絞る。型・境界・コピーコストが明確で、実装とベンチマークを検証しやすいためである。汎用 `Owned<T>` や `mixed` は初期 API に入れない。

### 4.1 Native API contract (PHP stub; 提案仕様)

```php
<?php
namespace Ownership;

final class OwnedVec {
    private function __construct() {}
    /** @param list<int> $values */
    public static function fromArray(array $values): self {}
    public function move(): self {}
    public function borrow(): VecReadLease {}
    public function borrowMut(): VecWriteLease {}
    public function isMoved(): bool {}
}

final class VecReadLease {
    private function __construct() {}
    public function count(): int {}
    public function get(int $index): int {}
    public function sum(): int {}
    /** @return list<int> */
    public function toArray(): array {}
    public function release(): void {}
}

final class VecWriteLease {
    private function __construct() {}
    public function count(): int {}
    public function get(int $index): int {}
    public function sum(): int {}
    /** @return list<int> */
    public function toArray(): array {}
    public function set(int $index, int $value): void {}
    public function push(int $value): void {}
    /** @param list<int> $values */
    public function appendMany(array $values): void {}
    public function pop(): int {}
    public function release(): void {}
}
```

実際のスタブは ext-php-rs の生成結果と照合し、宣言と実装が一致するよう CI で検査する。上記の空メソッドは署名を示すためのもので、PHP 実装ではない。

### 4.2 正常系

```php
use Ownership\OwnedVec;

$owner = OwnedVec::fromArray([1, 2, 3]);
$r1 = $owner->borrow();
$r2 = $owner->borrow();
assert($r1->sum() === 6);
assert($r2->get(0) === 1);
$r1->release();
$r2->release();

$w = $owner->borrowMut();
try {
    $w->push(4);
    assert($w->sum() === 10);
} finally {
    $w->release();
}

$next = $owner->move();
assert($owner->isMoved());
```

### 4.3 PHP alias semantics

```php
$a = OwnedVec::fromArray([1, 2, 3]);
$alias = $a;             // PHP の通常の代入。move ではない
$b = $a->move();        // 新しい owner object へ権限を移す
$alias->borrow();       // MovedValueException
```

`$alias` と `$a` は同じ owner object なので両方とも無効になる。新しい owner `$b` は有効。PHP の `&` 参照による変数の再代入までは制限しない。同じ借用オブジェクトを複数変数に保持しても、release は全エイリアスに反映される。排他性は借用 capability 単位であり、変数・Fiber・ユーザー単位ではない。

### 4.4 Scoped borrow helpers (Composer package)

```php
use function Ownership\withRead;
use function Ownership\withWrite;

$total = withRead($b, fn ($r) => $r->sum());
withWrite($b, function ($w) {
    $w->push(5);
});
```

`withRead` / `withWrite` は acquire → PHP callback → finally release を行う薄い PHP ラッパー。Rust 内部から任意の PHP callback を呼び出さない。callback の戻り値は任意だが、借用ハンドルを返しても scope 終了後は無効。例外はそのまま伝播する。可変借用中の変更は例外が起きてもロールバックしない。Generator を返す callback の本体は後から実行されることがあるため、scoped helper で遅延処理することは保証対象外（後からハンドルにアクセスすれば拒否される）。Fiber suspension 中は借用を維持する。

### 4.5 データ境界とコピー

- `fromArray` は入力を Rust にコピーし、入力 PHP 配列とは完全に分離する。`appendMany` も境界でコピーする。
- raw array 要素の型・キーを検査し、0 から連続する整数キーと実際の int のみを許容。数値文字列・float・object・nested array は拒否する。整数への暗黙変換は array 要素に対して行わない。scalar reference は v0 では拒否する方針とし、raw zval 検査で実現できることを確認する。
- PHP の通常の scalar 引数の coercion は PHP の呼び出し規則に従う。実装が独自に変換しないことをテストする。
- `toArray` は新しい PHP 配列を明示的に作る O(n) の snapshot。live reference ではない。
- `get` / `set` / `push` / `pop` は境界チェックを行う。`pop` の空配列、範囲外 index は例外。`sum` は checked addition で int overflow を拒否する。
- `appendMany` は全入力を検証してから変更する。通常の catchable error で部分書き込みを残さない。
- acquire / release / move は O(1)。`push` は amortized O(1)（再確保時に Rust 内部のコピーが起こり得る）。「ゼロコピー」は borrow / move の payload に限定し、PHP↔Rust の入出力には適用しない。

## 5. Ownership state machine

```mermaid
stateDiagram-v2
    [*] --> Available
    Available --> Shared: borrow()
    Shared --> Shared: borrow() / non-last release()
    Shared --> Available: last release()
    Available --> Exclusive: borrowMut()
    Exclusive --> Available: release()
    Available --> Moved: move() [old handle]
    Available --> Dropped: last owner ref destroyed
    Shared --> Dropped: last owner ref destroyed
    Exclusive --> Dropped: last owner ref destroyed
    Moved --> [*]
    Dropped --> [*]
```

move は旧 owner handle を `Moved` にし、同一 payload を保持する新 owner を `Available` として生成する。借用中は move 不可。`Dropped` は借用側から見た失効状態。所有者の最後の PHP object reference がなくなると payload は解放され、既存借用は失効する。

| 操作 | Available | Shared (n>0) | Exclusive | Moved |
|---|---|---|---|---|
| borrow | Shared(1) | Shared(n+1) | error | error |
| borrowMut | Exclusive | error | error | error |
| move | 新 owner / 旧 Moved | error | error | error |
| owner destruction | Dropped | Dropped | Dropped | no-op |
| isMoved | false | false | false | true |

Lease の独立状態は `Active / Released / OwnerDropped`。操作には Active と owner の生存、対応する借用種別が必要。release は全状態で idempotent とし、二重 release がカウントを壊してはならない。

### Invariants

- I1: 1 payload に対し有効な owner capability は高々 1 個。
- I2: `readers > 0` と `writer == true` は共存しない。
- I3: Active でない lease は payload を読めない・変更できない。
- I4: payload の変更は有効な write lease を通じてのみ可能。
- I5: move 前の owner object は復活しない。
- I6: move / acquire / release の成功時に payload の deep copy は起こらない。
- I7: PHP から任意の Rust 参照や raw pointer を取得できない。

## 6. Architecture

```mermaid
flowchart TD
    A[PHP Application / Laravel] --> B[Composer helpers + stubs]
    A --> C[Zend extension / ext-php-rs]
    B --> C
    C --> D[FFI adapter and error mapping]
    D --> E[Ownership core: state machine]
    E --> F[Native Vec i64 payload]
    G[Future: PHPStan / ownership analysis] -. diagnostics .-> A
```

### 6.1 Ownership core (pure Rust)

概念上のデータ構造。実際の型や命名は実装時に調整してよいが、公開セマンティクスを変えてはならない。

```rust
struct Owner<T> {
    slot: RefCell<Option<Rc<RefCell<State<T>>>>>,
}
struct State<T> {
    payload: T,
    borrow: BorrowState,
}
enum BorrowState {
    Available,
    Shared(NonZeroUsize),
    Exclusive,
}
struct Lease<T> {
    state: Weak<RefCell<State<T>>>,
    kind: LeaseKind,
    released: Cell<bool>,
}
enum LeaseKind { Read, Write }
```

`Owner` と `Lease` は Clone を実装しない。PHP ハンドルのエイリアスは Zend の object identity によって表現される。`Rc` の恒久的な強参照は owner のみに保持し、lease は `Weak` のみ保持する。操作中の一時強参照は許すが PHP callback や suspension を跨がない。通常状態では owner drop により payload が解放される。弱参照の制御ブロックは lease の生存中に残ることがある。

- `move` は slot 内の Rc を移し、旧 slot を `None` にする。新 owner の生成に失敗した場合に catchable error として復帰するなら旧 owner を維持する。PHP object allocation と state commit の順序を FFI spike で検証する。
- `acquire` は状態をチェックし、成功時にだけカウンタ/Exclusive を変更して lease を作成する。PHP wrapper の生成失敗でも借用状態を残さない（RAII guard 等）。カウンタ overflow は拒否する。
- `release` は同じ lease について一度だけ借用状態を戻す。Weak の upgrade に失敗したら no-op とする。
- lease wrapper の最終破棄時は Rust Drop によって自動 release。明示 release と同じ内部処理を通る。Destructor は PHP callback を呼ばず、panic しない。内部の release 競合を無視して借用を永久に残す実装は不可。通常の実行経路で reentrancy が起こらないことを確認し、異常時は fail-closed とする。
- `RefCell::try_borrow*` で内部競合を検出する。Rust の実参照は単一ネイティブ操作の間のみ有効。FFI を超えて保管するのは論理的な lease であり Rust の `&T` ではない。
- core は Zend 依存なし。状態遷移と操作を pure Rust として単体検証する。

v0 では global registry、整数 ID、generation counter は不要。Weak は元 allocation に結びつくため別 payload への誤接続を回避できる。将来 arena 等に移行する場合に限り generation ID を再検討する。

### 6.2 FFI adapter

`ext-php-rs` [3][4] を第一候補とし、動作確認したバージョンを Cargo.lock で固定する。汎用 Rust 型をそのまま PHP に export せず、`OwnedVec` / `VecReadLease` / `VecWriteLease` の concrete wrapper に変換する。Zend API に直接アクセスする箇所は最小限の adapter module に閉じ込める。

- Rust の `&mut self` が PHP エイリアスや reentrancy によって重複しない設計にする。原則 `&self` + 内部可変性、PHP callback 不使用。
- PHP 値の型検査・変換と PHP への結果返却は、可能な限り Rust state の borrow guard 外で行う。PHP callback を起こし得る Zend API や zval destructor を guard 保持中に実行しない。
- PHP exception、Rust panic、Zend bailout は同一ではない。panic を FFI 境界の外へ unwind させないこと、bailout が Rust destructor を迂回し得ることを検証する。`catch_unwind` を bailout 対策として扱わない。復帰可能エラーと request-fatal の区別を明文化する。
- Zend object lifecycle / `free_obj` の経路で Rust Drop が実行されることを確認する。正常終了、例外、GC、worker の複数 request を試験する。
- clone、serialize/unserialize、dynamic properties、任意の構築、reflection 等による無効オブジェクト生成を拒否するか、未初期化状態を安全に拒否する。final / no-dynamic-properties / non-serializable class flags [5] と uncloneable handler の利用を検証する。
- `get_object_vars`、debug output、比較、cast で payload や内部権限を露出しない。v0 の `==` は ownership equality API として保証しない。
- ZTS は未サポート。NTS の単一 request 内のみを保証し、モジュールグローバルに Rc や zval を保持しない。

### 6.3 Error model

| PHP exception | 条件 |
|---|---|
| `Ownership\MovedValueException` | move 済み owner の操作 |
| `Ownership\BorrowConflictException` | 読み書き競合、借用中の move |
| `Ownership\ReleasedLeaseException` | release 済み lease の操作 |
| `Ownership\OwnerDroppedException` | owner 消滅後の未 release lease の操作 |
| `InvalidArgumentException` | 不正な array shape / element / reference |
| `OutOfBoundsException` | index 不正、空 vec の pop |
| `OverflowException` | checked sum / 借用カウンタ overflow |
| `Ownership\InternalStateException` | 内部状態の矛盾、復帰可能な再入競合 |

最初の 4 種は `Ownership\OwnershipException extends LogicException` を共通基底とする。InternalStateException も同基底とし、内部異常は失敗状態を隠さず記録する。データ変換の TypeError や allocation failure 等 PHP エンジン由来の例外は必要に応じて区別する。error precedence: lease が release 済みなら ReleasedLease、そうでなく owner が消滅なら OwnerDropped、次に内部状態、最後に operation-specific validation（PHP 引数型検査は先行し得る）。

## 7. Practical use cases and roadmap

MVP の `OwnedVec` は保証とコストを検証するための最小プロダクトであり、Laravel の一般的な業務オブジェクトを直接保護するものではない。実用性は以下の仮説を順に検証する。

### Phase 2: Native payload types

- `OwnedBytes`: バイナリセーフな native buffer、parse / checksum / batch transform など PHP へのコピーを最小化できる処理。PHP string として取り出す操作は明示的 copy。
- `OwnedValue` / `OwnedMap`: Rust 管理の scalar/list/map tree。キーの PHP 互換性（numeric-string normalization、integer key、挿入順）を別設計で定義する。PHP object/resource は保持しない。再帰深度・要素数・サイズ制限を定義し、循環参照は拒否する。
- 実測で有用性が確認できる操作のみ batch API として提供する。細粒度 getter を大量に呼ぶ設計は FFI コストが支配的になり得る。

### Phase 3: Domain capabilities / Laravel integration

- 消費済み command / token の再利用防止、build 後 builder の失効、リソース利用終了後の再操作防止などを検証する。
- 消費 API を別途設計する。move は所有権移動であり、一度だけの消費や DB トランザクションの atomicity を意味しない。
- DB connection や Eloquent Model を Rust の opaque handle に包むだけでは、PHP 側に既存参照が残っていれば安全性を保証できない。これらを v0 の保証と混同しない。
- DI container で owner を singleton として共有することは alias を増やす。request scope と lifecycle のガイドを作る。

### Phase 4: Optional static analysis (PHPStan)

PHPStan の custom rules / collectors / stub support [6][7] を調査する。runtime を authoritative とし、静的解析は補助機能とする。

- PHPDoc `list<int>` と native class stub、scoped helper の template 型を提供する。
- 第一段階は単一関数内の explicit move 後利用、既知 alias 経由の利用、明らかな borrow conflict、release 後利用、callback からの lease escape を検出する。
- 状態は owner `Available / Shared / Exclusive / Moved / Unknown`、lease `Active / Released / Unknown`。branch merge では複数の可能状態を join し、確実な違反と可能性のある違反を分ける。alias group は変数名ではなく抽象 owner identity に結びつける。
- CFG 上で loops, early return, try/finally, branches を解析する。未知の動的呼び出し、property/array escape、by-ref assignment、closures は保守的に Unknown に昇格させる。完全な alias analysis / NLL / interprocedural soundness は主張しない。
- PHPStan の公開拡張 API で必要な CFG/flow 情報を安定して取得できるか spike を行う。難しければ AST/CFG を自前で構築する独立解析器を選択し、PHPStan 連携は diagnostics adapter に限定する。
- 将来 `#[Consumes]` 等の関数契約を検討するが、注釈だけで runtime の保証を置換しない。

### Phase 5: Native PHP objects research

```php
// 研究用の構文イメージ。現時点の API ではない。
#[Owned]
final class Order { /* ... */ }
```

Zend object handlers（read/write property、get_property_ptr_ptr、clone、get_gc 等）[8] を利用し、既存クラスへの制約を適用できるか別 spike を実施する。内部関数、property hooks、Reflection、ネストした object、参照代入、ArrayAccess、serialization、OPcache/JIT の迂回経路を列挙し、すべて閉じられる証拠が得られない限り「任意の PHP object の深い不変性」を保証しない。opcode hook は最後の選択肢。デフォルト動作や通常の代入セマンティクスは変更しない。

## 8. Repository layout

```text
ext-ownership/
  Cargo.toml                  # workspace
  Cargo.lock
  crates/
    ownership-core/           # pure Rust, no PHP/Zend
      src/{lib,state,owner,lease,error}.rs
      tests/
    ownership-php/            # cdylib; ext-php-rs adapter
      src/{lib,vec,error,ffi}.rs
  php/
    composer.json             # helpers; require ext-ownership
    src/                      # withRead, withWrite
    stubs/                    # native API signatures
    tests/                    # PHP integration tests
  tests/phpt/                 # engine behavior and error regression
  benchmarks/                 # PHP baseline + native + raw arrays
  docker/                     # reproducible PHP/Rust build
  docs/                       # design, API guarantees, results, ADRs
  .github/workflows/          # lint, tests, compatibility matrix
  README.md
  LICENSE
```

OSS license は MIT を暫定候補とし、公開前に作者が決定する。名称・Packagist/PECL/crates.io の衝突確認も公開前に行う。

## 9. Testing strategy

### 9.1 Rust core

- state transition table の全セル（成功・失敗）。失敗時に state と payload が変化しないこと。
- 多重 shared、最後の release、排他的 write、move 後旧 owner 無効、owner drop、lease drop、二重 release。
- property-based test: acquire/read/write/release/move/drop のランダム列を reference model と比較する。移動・借用ハンドルの識別子をモデルに含める。
- Miri を core の対応テストに適用し、unsafe-free を原則とする。依存ライブラリや FFI の安全性まで保証したとは主張しない。

### 9.2 PHP integration / PHPT

| Case | Expected |
|---|---|
| 2 readers → writer | conflict |
| writer → reader / writer / move | conflict |
| readers → move | conflict |
| last reader released → writer | success |
| alias assignment → explicit move → old alias operation | MovedValueException |
| lease alias / captured lease → release | all aliases invalid |
| unset one owner alias | other owner alias remains usable |
| last owner object destroyed while lease alive | OwnerDroppedException |
| last lease object destroyed without release | next acquire succeeds |
| scope callback throws | finally release; exception preserved; prior writes retained |
| Fiber suspends during write; other Fiber attempts read | conflict until release |
| Fiber suspends during shared borrow | multiple reads allowed; write denied |
| clone / serialize / unserialize / Reflection bypass | rejected or invalid object safely rejected |
| input array mutation after import / snapshot mutation | managed payload unchanged |
| invalid keys, nested array, object, references, empty pop, overflow | defined error; no unexpected mutation |
| PHP `&` alias, closure capture, GC cycle outside native payload | invariants maintained |
| repeated create/move/release/drop | no stale access; no crash; bounded retained memory |

PHPT に加えて PHPUnit で Composer helpers を検証する。OPcache off/on、JIT off/on（利用可能な環境）を比較する。CLI だけでなく PHP-FPM の worker reuse を release gate とする。PHP process の異常終了を別プロセスで検査し、bailout 時の request cleanup とメモリ残留の有無を評価する。

### 9.3 CI

- `cargo fmt --check`, clippy, core unit/property tests。
- PHP 8.4/8.5 NTS Linux x86_64、debug / release build、PHPT / PHPUnit。
- OPcache/JIT smoke, php-fpm repeated request smoke, memory check（Valgrind または対応 sanitizer）。
- PHP 8.3 / 8.6、macOS arm64、ZTS は compatibility spike 後に追加。未検証環境はサポート済みと記載しない。
- CI で extension 未ロード時に skip されて全件成功扱いにならないよう、ロード確認を必須にする。

## 10. Performance and acceptance criteria

### 10.1 Benchmark design

比較対象: (A) 通常の PHP array/COW、(B) 原記事の方式を参考にした純 PHP ownership 実装（同じ保証に近づけたもの）、(C) Rust extension。比較の意味論が異なる箇所は明示し、A を安全性等価とは扱わない。記事由来のコードを再利用する場合はライセンス確認を行う。

| Scenario | Size |
|---|---|
| import / export | 10, 1k, 100k, 1M elements |
| move / acquire / release only | 同上 |
| nested shared acquire | 1, 2, 100 leases |
| repeated scalar get / push | 1k, 100k calls |
| native sum / batch append | 1k, 100k, 1M elements |
| mixed workload | import → 100 reads/writes → export |

wall time、median、p95、peak RSS、PHP memory usage、native allocation / payload copy instrumentation を取得。PHP memory accounting だけでは Rust allocations を観測しきれない。warmup、複数 process runs、CPU/OS/PHP/Rust/OPcache/JIT 条件、raw data を保存する。借用中の処理量と snapshot 生成コストは切り分け、end-to-end の比較も必ず行う。

### 10.2 Acceptance gates

1. **Correctness:** state machine / invariant の全必須テストが成功する。PHP alias、closure escape、Fiber、GC、clone 等の既知迂回経路で禁止操作が通らない。
2. **Complexity:** acquire/release/move に payload clone がないことを code review と allocation/copy instrumentation で確認する。payload サイズ増加に対して O(1) の挙動を計測する。
3. **Native safety:** core に不要な unsafe がない。FFI の unsafe を列挙し、panic/bailout/lifecycle の検証で crash、UAF、二重解放、継続的なメモリ増加を観測しない。テスト範囲を明記する。
4. **Compatibility:** 対象 PHP/architecture の CI と php-fpm smoke が成功する。
5. **Utility hypothesis:** コピーが多い純 PHP ownership baseline に対し、大きな payload の借用中心ワークロードで明確な優位性があること。暫定目標: 100k elements の同等処理で中央値 2x 以上高速、または peak RSS 30% 以上削減（両方と end-to-end の値を公開）。この閾値は採否判断の仮説で、実測保証ではない。
6. **Honesty:** 通常 PHP array より遅いケース、FFI 境界コスト、import/export での損失を README に掲載する。優位性がない場合は native 実装の範囲を再検討し、数字を都合よく選ばない。

## 11. Risks / alternatives

| Risk / alternative | Decision or mitigation |
|---|---|
| Pure PHP 実装の方が導入容易 | baseline として維持。性能・保証に優位性がなければ native 化を再考 |
| PHP zval を直接保護すれば既存型を使える | v0 では採用しない。alias graph と engine bypass が難しく、Rust の型安全だけでは保証不能 |
| `RefCell` 単体では PHP lease を保持できない | 論理 borrow state と Weak handle を組み合わせる |
| PHP object handle の alias を禁止できない | object capability 単位で失効。variable-level uniqueness は non-goal |
| 強参照 lease が owner を延命する | Weak を採用し owner drop で fail-closed |
| Rust memory が PHP memory_limit に反映されない可能性 | native allocation の会計を計測し、MVP で bounded capacity を採用。運用前に request/worker 上限設計 |
| FFI reentrancy / panic / bailout | callback を PHP wrapper に限定、guard 外で変換、lifecycle spike を必須にする |
| API の使い勝手が悪い | scoped helpers と batch API。明示 move の設計コストは利用者に説明 |
| PHPStan だけで十分 | 実行前検出には有用だが動的 alias と runtime の保証は別。将来併用 |
| extension の導入負担 | Docker、source build、stubs、明示的な ext-ownership 依存。無保証の silent PHP fallback は禁止 |

MVP の native payload 上限は暫定で 1 owner あたり 1,000,000 i64 elements とする（約 8 MB の logical payload、実容量・一時変換は別）。`try_reserve` 等による fallible allocation、容量計算 overflow の検査、上限超過例外を実装する。複数 owner の合計、Vec capacity、PHP 配列変換や request-fatal での残留も考慮しなければならず、この上限だけで memory_limit を保証できない。production release 前に aggregate budget / request accounting を設計し、FPM の長時間実行で検証する。

## 12. Implementation plan / stop gates

### P0 — Feasibility spike

1. ext-php-rs の pinned version で最小 extension を PHP 8.4/8.5 にロードする。
2. Rust struct wrapper から private construction、final、uncloneable、non-serializable、no-dynamic-properties を検証する。
3. Rust Drop と PHP object lifecycle、alias、unset、reflection、exception、Fiber、FPM request reuse を最小コードで検証する。
4. raw zval list/int/reference の検証、catchable error と bailout の扱い、owner/lease wrapper の生成失敗時の rollback を確認する。
5. `docs/adr/0001-ffi-feasibility.md` に実測、利用 API、未解決事項を記録する。

**Stop gate:** 迂回経路による UB や状態破壊を防げない、または release/Drop の安全な実装が確認できない場合は、MVP の API/FFI binding を再設計する。VM hook に飛びつかない。

### P1 — Pure Rust core

state machine、owner/lease、Vec operations、error model、capacity limit、property tests を実装する。PHP 依存なしで tests を実行し、invariants を確認する。

### P2 — Native PHP extension

OwnedVec/leases の binding、exception mapping、stub generation、PHPT を実装。P0 の結論を反映する。Composer helper と PHP integration test を追加する。

### P3 — Benchmark and packaging

通常 PHP 配列・純 PHP ownership・native の benchmark を実施する。結果を JSON/CSV と Markdown で保存し、README に保証・制約・build 手順・例・実測値を記載する。

**Go/no-go:** §10 の gate を満たした場合に v0.1 experimental release を検討する。性能目標未達なら use case / API を再考し、保証違反や lifecycle の問題が残る場合は配布しない。production-ready とは呼ばない。

### P4+ — Expansion

Phase 2〜5 のそれぞれについて独立の Design Doc/ADR を作成し、MVP の保証を壊さず拡張する。初期 PR に含めない。

## 13. Agent handoff / Definition of Done

この文書は実装エージェントへの初期契約として用いる。最初は P0 だけを実行し、検証したコード、コマンド、ログ、ADR を残す。その結果が green の場合に P1→P2→P3 と順次進める。未解決の設計リスクを隠すための silent fallback は行わない。

- Rust / PHP のテストを実際に実行する。未実行のテストを成功と報告しない。
- 実装前に invariant と失敗系を test-first で定義する。
- unsafe、Zend ABI、エラー処理、lifecycle の変更は独立 PR とし、レビューを必須とする。
- API contract を変更する場合は ADR に理由・代替案・互換性への影響を記録する。
- 完了報告には再現可能な build/test/benchmark コマンド、テスト結果、性能データ、既知の制約、残存リスク、次の推奨 PR を含める。
- VM opcode hook、任意 PHP object の制御、PHPStan 本体の改変は初期タスクから除外する。

## 14. References

以下は設計根拠の参照先。API / version compatibility は実装時に再確認すること。

1. uzuraming, [RustでLaravel作んな、PHPで所有権作んぞ](https://zenn.dev/uzuraming/articles/31049cd841c436), 2026-12-03.
2. PHP Manual, [Objects and references](https://www.php.net/manual/en/language.oop5.references.php).
3. ext-php-rs, [Classes: flags, lifetime restrictions, cloning, exceptions](https://ext-php.rs/macros/classes.html).
4. [extphprs/ext-php-rs](https://github.com/extphprs/ext-php-rs).
5. php-src, [Zend class flags (zend_compile.h, PHP 8.4 branch)](https://github.com/php/php-src/blob/PHP-8.4/Zend/zend_compile.h). Exact flag exposure through the pinned binding is a P0 check.
6. PHPStan, [Custom Rules](https://phpstan.org/developing-extensions/rules) / [Collectors](https://phpstan.org/developing-extensions/collectors).
7. PHPStan, [Stub Files](https://phpstan.org/user-guide/stub-files).
8. PHP Internals Book, [Object handlers (PHP 7; conceptual reference, not current ABI)](https://www.phpinternalsbook.com/php7/classes_objects/object_handlers.html).

## 15. Open decisions

- ext-php-rs の pin、PHP 8.6 等の互換性、release artifact の配布形式。
- FFI wrapper の生成失敗・Zend bailout に対する具体的 lifecycle 戦略。
- native memory の request aggregate accounting、容量上限の最終値。
- `OwnedBytes` / `OwnedValue` / domain capability のどれを v0.2 の最優先にするか（benchmark と利用者の課題から判断）。
- PHPStan と独立 CFG analyzer の分担。
- OSS 名称、license、公開先。

本書は設計提案であり、extension のコンパイル・実行・ベンチマークはまだ行っていない。特に ext-php-rs の現行 API がすべての class flag / lifecycle 要件を満たすかどうかは P0 で確認する。
