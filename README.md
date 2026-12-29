# 医療施設マスタAPI

全国8つの地方厚生局が公開する「保険医療機関・保険薬局の指定一覧」を毎日自動で取得・構造化し、
病院・診療所・歯科診療所・薬局の検索APIとして提供する Laravel アプリケーションです。

- 対象: 全国47都道府県・約22万施設（病院 / 診療所 / 歯科診療所 / 薬局）
- 更新: 各局サイトを毎日確認し、新しい版が公開されていれば自動で取込
- 提供: 認証不要・読み取り専用の REST API（OpenAPI 仕様書付き）

## 主な機能

- **施設の検索・詳細取得API** — 都道府県・施設種別・指定状態・地方厚生局・診療科目・指定年月日での絞り込みと、施設名・住所のあいまい検索
- **表記ゆれを吸収した検索** — 全角/半角、異体字（例: 髙→高）、番地の「ー」と「-」の混在を正規化して検索
- **8局の差異を吸収する取込パイプライン** — 局ごとに異なるページ構造・ファイル形式（単一xlsx / 複数シート / 県別zip 等）を個別のリゾルバ・展開処理で吸収
- **変化の記録と履歴API** — 毎月の公開データを比較して新規・廃止・変更を記録し、全国の変化の一覧と施設ごとの履歴として提供（取込開始時の全件や取り込み直しによる差分は、実際の変化と区別）
- **新規開業の検索** — 指定年月日と登録理由（新規・交代・移転など）で絞り込み、「今月新規開業した施設」を取得

## 技術スタック

| 分類 | 使用技術 |
|---|---|
| 言語・フレームワーク | PHP 8.5 / Laravel 13 |
| データベース | MySQL 8.4 |
| 非同期処理 | Laravel Queue（database ドライバ）+ Job Batching |
| API仕様書 | [dedoc/scramble](https://scramble.dedoc.co/)（FormRequest / API Resource から OpenAPI を自動生成） |
| 開発環境 | Laravel Sail（Docker） |
| テスト・整形 | PHPUnit / Laravel Pint |

## API

| メソッド | パス | 内容 |
|---|---|---|
| GET | `/api/v1/medical-facilities` | 施設一覧・検索（ページネーション付き） |
| GET | `/api/v1/medical-facilities/{id}` | 施設詳細 |
| GET | `/api/v1/medical-facilities/{id}/events` | 施設の履歴（新規・廃止・変更） |
| GET | `/api/v1/medical-facilities/{id}/opening-hours` | 施設の診療時間・休診日（厚生労働省「医療情報ネット」） |
| GET | `/api/v1/medical-facility-events` | 全国の変化の一覧（ページネーション付き） |
| GET | `/api/v1/stats/facilities` | 施設数の集計（月・市区町村・診療科目ごと） |
| GET | `/api/v1/stats/facility-events` | 新規・廃止の件数の集計（月・市区町村ごと） |
| GET | `/api/v1/holidays` | 祝日の一覧（内閣府の「国民の祝日」） |
| GET | `/api/v1/stations` | 駅の検索（駅名から位置。国土交通省「国土数値情報（鉄道データ）」） |
| POST | `/mcp` | MCP サーバー（Claude などの AI から施設を探す。下記「AI から使う（MCP）」） |
| GET | `/api/v1/options` | 絞り込みの選択肢（都道府県・施設種別・診療科目など） |
| GET | `/api/v1/exports` | 一括ダウンロードのファイル一覧（都道府県ごと・全体の CSV / JSON Lines） |

一覧APIの主なクエリパラメータ:

| パラメータ | 内容 |
|---|---|
| `medical_institution_code` | 10桁の医療機関コード（カンマ区切りで最大100件） |
| `q` | 施設名・住所のあいまい検索（表記ゆれを吸収）。空白で区切ると、すべての語を含む施設（例: `札幌 眼科`、最大5語） |
| `prefecture_code` | 都道府県コード（`01`〜`47`） |
| `institution_type` | 施設種別（1: 病院 / 2: 診療所 / 3: 歯科診療所 / 4: 薬局） |
| `status` | 指定状態（1: 指定中 / 2: 廃止 / 3: 休止） |
| `bureau_code` | 地方厚生局（1: 北海道 〜 8: 九州） |
| `department_category` | 診療科目の大分類（1: 内科 / 5: 眼科 など26分類） |
| `designated_from` / `designated_to` | 指定年月日の範囲（`YYYY-MM-DD`、両端を含む） |
| `designation_reason` | 登録理由（`新規` / `交代` / `組織変更` / `移転` など） |
| `e_prescription` | 電子処方箋への対応（`true`: 対応している施設 / `false`: 対応していない施設。`1` / `0` も可）。厚生労働省の対応施設リスト（毎週更新）による |
| `latitude` / `longitude` / `radius` | 近隣検索。指定した地点から `radius` メートル以内（既定1000、最大20000）の施設を近い順に返し、各施設に `distance`（メートル）を付ける。`sort` と併用するとその順 |
| `municipality_code` | 市区町村コード（5桁、例: `13101` 千代田区） |
| `open_at` | この日時に受付中の施設（ISO 8601。時差の指定がなければ日本時間、例: `2026-10-05T10:30`）。下記「診療時間・休診日」の判定方法を参照 |
| `travel` / `wait` | 到着のころに受付中の施設。`travel`（`walk` / `car`）で、`open_at` を出発時刻として施設ごとの到着の目安で判定し、`wait`（0〜60分）で到着からその分数以内に受付が始まる施設も含める。下記「診療時間・休診日」を参照 |
| `updated_since` | この日時以降に内容が変わった施設（ISO 8601、例: `2026-10-01T05:00:00Z`。廃止・再開も含む） |
| `sort` | 並び順（`designated_on` / `-designated_on`: 指定年月日の古い順 / 新しい順、`updated_at` / `-updated_at`: 内容が変わった日時の古い順 / 新しい順。省略時は id 順） |
| `per_page` | 1ページの件数（既定25、最大100） |
| `page` | ページ番号。**最初の1万件まで**（上限は `meta.max_page`。`per_page=100` なら100ページ）。それより先は422 |
| `pagination=cursor` | カーソル方式のページ送り（件数の上限なし）。次のページは `links.next` で取得する。id 順か `sort=updated_at` のときだけ使える。壊れたカーソルや、別の並び順で取得したカーソルは 422 |

種別・状態などの項目は `{"code": 値, "label": 日本語名}` の形で返します。`code` はそのまま対応する絞り込み条件に渡せます。絞り込み画面の選択肢は `/api/v1/options` でまとめて取得できます（1日キャッシュ可能、ETag 対応）。

```jsonc
// GET /api/v1/options
{
  "data": {
    "prefectures": [{ "code": "01", "label": "北海道", "bureau": { "code": 1, "label": "北海道厚生局" } } /* …47件 */],
    "institution_types": [{ "code": 1, "label": "病院" } /* … */],
    "statuses": [/* … */], "bureaus": [/* … */], "department_categories": [/* 26分類 */],
    "event_types": [{ "code": 1, "label": "新規" }, { "code": 2, "label": "廃止" }, { "code": 3, "label": "変更" }],
    "geocode_levels": [{ "code": 1, "label": "住居" } /* 街区・地番・地番（枝番なし）・町丁目・医療情報ネット・国土数値情報 */],
    "designation_reasons": ["新規", "組織変更", "交代", "移動", "移転", "その他", "継承"]  // 代表的な値（元データは自由記述）
  }
}
```

```http
GET /api/v1/medical-facilities?q=札幌&institution_type=1&per_page=1
```

たとえば「2026年8月に新規開業した施設（新しい順）」は次のように取得できます。登録理由が `交代`（開設者の交代）や `移転` の施設は、指定年月日が新しくても新規開業ではないため、`designation_reason=新規` で除外します。

```http
GET /api/v1/medical-facilities?designated_from=2026-08-01&designated_to=2026-08-31&designation_reason=新規&sort=-designated_on
```

```jsonc
{
  "data": [
    {
      "id": 1,
      "facility_code": "0112489",
      "medical_institution_code": "0110112489",  // 全国で一意な10桁のコード
      "institution_type": { "code": 1, "label": "病院" },
      "status": { "code": 1, "label": "指定中" },
      "bureau": { "code": 1, "label": "北海道厚生局" },
      "name": "医療法人　愛全病院",
      "name_kana": "イリョウホウジン アイゼンビョウイン",  // 医療情報ネットのフリガナ（照合できない施設は null）
      "prefecture_code": "01",
      "prefecture": { "code": "01", "label": "北海道" },
      "municipality": { "code": "01107", "label": "札幌市南区" },
      "postal_code": "005-0813",
      "address": "札幌市南区川沿１３条２丁目１番３８号",
      "location": {  // 住所から求めた座標（求められなかった施設は null）
        "latitude": 42.96, "longitude": 141.32,
        "level": { "code": 2, "label": "街区" }  // 精度: 住居 / 街区 / 地番 / 地番（枝番なし） / 町丁目 / 医療情報ネット / 国土数値情報
      },
      "phone_number": "011-571-5670",
      "website_url": null,  // 医療情報ネットに載っているホームページ（http:// か https://。なければ null）
      "bed_counts": { "一般": 231, "療養": 206 },
      "department_categories": [
        { "code": 1, "label": "内科" },
        { "code": 9, "label": "リハビリテーション科" }
      ]
      // ...
    }
  ],
  "meta": {
    "current_page": 1,
    "total": 196,
    "attribution": {
      "notice": "本APIのデータは、各地方厚生局が公開する…を加工して作成しています。",
      "license": { "name": "公共データ利用規約（第1.0版）", "url": "https://www.digital.go.jp/…" },
      "disclaimer": "データの正確性・完全性は保証しません。…",
      "sources": [ /* 8局の出典URL */ ],
      "address_source": { "name": "アドレス・ベース・レジストリ（デジタル庁）…", "url": "https://www.digital.go.jp/policies/base_registry_address" }
    }
  }
}
```

### 一括ダウンロード

全件を API で取得すると全国で約2,250回の呼び出しになるため、毎日の取込の後に、取り扱う範囲の全施設（廃止を含む）をファイルで提供しています。

```jsonc
// GET /api/v1/exports
{
  "data": {
    "generated_at": "2026-10-01T22:10:05.000000Z",
    "data_updated_at": "2026-10-01T20:41:12.000000Z",   // ファイル内で最も新しい updated_at
    "files": [
      { "name": "medical-facilities-13.csv.gz", "format": "csv", "prefecture": { "code": "13", "label": "東京都" },
        "records": 23810, "size": 1180000, "sha256": "…", "url": "https://…/api/v1/exports/medical-facilities-13.csv.gz" },
      /* …都道府県ごとの csv / jsonl と、全体の medical-facilities-all.csv.gz / .jsonl.gz */
    ]
  }
}
```

- **形式**: どちらも gzip 圧縮、UTF-8（BOM なし）です。
  - **JSON Lines**（`.jsonl.gz`）: 1行1施設。施設詳細 API と同じ形です。
  - **CSV**（`.csv.gz`）: 見出し行付き、RFC 4180 形式。種別などはコードと名前を別の列にし、診療科目は `|` 区切り（例: `1|5` と `内科|眼科`）、`designation_history` と `bed_counts` は JSON 文字列です。表計算ソフトで数式として実行されないよう、`=` `+` `-` `@` で始まる文字列には先頭に `'` を付けます（JSON Lines は元の値のまま）。
- **更新**: 毎日 07:10（日本時間）に、データが変わっていれば作り直します。変わっていなければファイルも `ETag`（SHA-256）も変わりません。
- **検証**: ダウンロードしたファイルは `sha256` で検証できます。`If-None-Match` を付けると、変わっていなければ 304 を返します。
- **差分との組み合わせ**: ファイルで全件を取り込んだあと、`data_updated_at` を起点に `updated_since` で差分を取得できます（次の節）。
- 出典表示は `GET /api/v1/exports` の `meta.attribution` にあります。ファイルを再配布する場合も、出典の表示が必要です（「データの出典・利用条件」を参照）。

### 差分の同期

施設データを自分のシステムに取り込んで使う場合は、初回に全件を取得したあと、変わった施設だけを取得できます。

1. 初回: 一括ダウンロードのファイルで全件を取り込み、`data_updated_at` を保存する（API で取得する場合は `pagination=cursor&sort=updated_at&per_page=100` で `links.next` が `null` になるまでたどり、最も新しい `updated_at` を保存する）
2. 以降: `GET /api/v1/medical-facilities?updated_since={保存した updated_at}&sort=updated_at&pagination=cursor&per_page=100` で変わった施設だけを取得し、`links.next` が `null` になるまでたどって、`id` で上書きする

- **ページ番号（`page`）ではなく、カーソル方式（`pagination=cursor`）を使ってください。** ページ番号は最初の1万件までしか進めず、パーサーの修正などで1日に1万件以上が変わることもあります。カーソル方式は「前のページの最後の施設（`updated_at` と `id`）より後」を取得するので、件数に上限がなく、同じ時刻に更新された施設が何百件あっても取りこぼしません（取込は1秒に数百件を保存するため、`updated_since` の時刻を進めていく方法では先へ進めないことがあります）。

- `updated_at` は施設の内容が実際に変わったとき（廃止・再開と、座標の追加・変更を含む）だけ更新され、変化のない取込では変わりません。廃止された施設は削除されず、`status` が「廃止」になります。
- `updated_since` はその日時ちょうどの施設も含むため、前回の最後の施設が再び返ることがあります。`id` で上書きすれば問題ありません。
- データが変わるのは毎日の取込と座標の付与（日本時間 05:00〜07:00 頃）のときだけです。この時間を避けて同期すると、ページの途中でデータが変わることはありません。

### 変化の一覧・施設の履歴

毎月の公開データを前月分と比較して、施設の**新規**・**廃止**・**変更**を記録しています。

```http
GET /api/v1/medical-facility-events?event_type=1&prefecture_code=13&occurred_from=2026-10-01
```

```jsonc
{
  "data": [
    {
      "id": 230001,
      "event_type": { "code": 3, "label": "変更" },
      "origin": { "code": 2, "label": "検知" },
      "occurred_on": "2026-10-01",
      "detected_at": "2026-10-15T20:30:12.000000Z",
      "changes": [
        { "attribute": "status", "old": { "code": 1, "label": "指定中" }, "new": { "code": 3, "label": "休止" } },
        { "attribute": "phone_number", "old": "03-1111-1111", "new": "03-2222-2222" }
      ],
      "facility": { "id": 1234, "name": "…" /* 施設詳細と同じ形 */ }
    }
  ]
}
```

- **絞り込み**: `event_type`（1: 新規 / 2: 廃止 / 3: 変更）、`occurred_from` / `occurred_to`、`detected_since`、施設の `prefecture_code` / `institution_type`、`per_page`
- **`occurred_on` の意味**: 変化が載った公開データの日付です（各局は月1回更新）。実際の開業日・廃止日ではありません。開業日を知りたい場合は、施設の `designated_on`（指定年月日）を使ってください。
- **前回の確認以降の変化**: 公開データは日付の数日〜数週間後に取り込むため、`occurred_on` で絞ると取りこぼします。`detected_at`（取り込んで検知した日時）を保存し、次回は `detected_since`（ISO 8601）に渡してください。
- **記録の種類（`origin`）**: 変化の一覧は、公開データ間で見つかった変化（検知）だけを返します。取込を始めた時点の全施設（初回取込）と、取り込み直しによる差分（再処理）は含みません。施設の履歴では、初回取込を「掲載開始」の記録として含めます。
- **再開**: 過去に廃止された施設が再び掲載された「新規」には `is_reopening: true` が付きます。
- **個人名**: 開設者名・管理者名の変更は、`changes` に含めません。
- 記録は運用を始めてから蓄積されるため、最初の1〜2か月は変化の一覧が空になります。

### 診療時間・休診日

厚生労働省「医療情報ネット」のオープンデータ（年2回、6月・12月に更新）から、施設の診療時間と定休日を返します。

```http
GET /api/v1/medical-facilities/1234/opening-hours
```

```jsonc
{
  "data": {
    "published_on": "2026-06-01",
    "schedules": [
      {
        "departments": ["内科", "小児科"],  // 同じ診療時間の診療科をまとめたもの（薬局は空）
        "slots": [
          {
            "number": 1,  // 時間帯（午前・午後など）
            "days": [
              { "day": "mon", "opens": "09:00", "closes": "12:30", "reception_opens": "08:45", "reception_closes": "12:00" }
              // day: mon〜sun、holiday（祝日）。診療しない曜日は含まない
            ]
          }
        ]
      }
    ],
    "closures": {
      "weekly": ["sun"],                       // 毎週の休み
      "monthly": [{ "week": 2, "day": "wed" }], // 決まった週の休み（第2水曜）
      "holidays": true,                        // 祝日に休むか（不明は null）
      "other": "年末年始"                       // その他（自由記述）
    }
  }
}
```

- **照合**: 医療情報ネットの施設は厚生局のデータと共通のコードを持たないため、同じ市区町村・施設種別で名称（または所在地）が一致する施設が1つだけ見つかったときに返します。見つからないときは `data` が `null` です。照合できる施設は、病院・薬局で約94%、診療所・歯科診療所で約80%です（2026年6月版）。照合は毎朝（`facilities:assign-opening-hours`）行うため、新しく載った施設は翌朝から返ります。
- **時刻**: 公開データのまま `HH:MM` で返します。終了が開始より早いもの（夜間など）もそのままです。受付時間は時間帯をまたいで1つの時間帯にだけ入っていることがあります。
- **鮮度**: `published_on` の時点の情報です。臨時の休診や最近の変更は含まないため、画面に出すときは「最新の情報は医療機関に確認してください」などの注意書きを添えてください。
- **受付中の施設を探す（`open_at`）**: 一覧APIに `open_at` を渡すと、その日時に受付中の施設だけを返します。
  - 診療科ごと・曜日ごとに、受付時間が載っていれば受付時間、なければ診療時間で判定し、どれかの診療科が開いていれば対象にします（薬局は営業時間）。
  - 祝日（`GET /api/v1/holidays` の日）は「祝」の時刻で判定します。終了が開始より早い時刻は、翌日の早朝まで開いているものとして扱います。
  - 毎週の休み・祝日の休みがある曜日は、時刻が載っていても対象外にします。「第2水曜」のような休みは、その週だけ対象外にします。
  - 年末年始（12月25日〜1月9日）は、自由記述（`closures.other`）に書かれた日付（「12月30日」「12/30～1/3」など）を休みとして対象外にします。日付のない「年末年始」は12月31日〜1月3日の休みとみなします（日付を書いている施設の9割がこの4日間とも休みのため）。「12/30午後」のような半日の休みや、「年末年始も診療」のように開いていることに触れた行は反映しません。お盆などのほかの自由記述の休みは判定できません。
  - 照合できなかった施設は、開いていても返りません。
- **着くころに受付中の施設を探す（`travel`・`wait`）**: 近隣検索（`latitude`・`longitude`）で `open_at` を出発時刻とし、施設ごとの到着の目安の時刻で判定します。朝の開院前に探すと、着くころに開く施設も見つかります。
  - 到着の目安は、直線距離を1.3倍（道の曲がりの分）して、徒歩（`travel=walk`）は分速80m、車（`travel=car`）は時速20kmで割った目安です。経路検索はしません。
  - `wait=30` なら、到着から30分以内に受付が始まる施設も含めます。
  - 各施設に、到着の目安 `arrives_at` と受付が終わる日時 `open_until` が付きます。到着の時点でまだ受付前なら、受付が始まる日時 `opens_at` も付きます。
  - 到着が日付をまたぐとき（深夜の出発）は、翌日の受付時間で判定します。

```http
GET /api/v1/medical-facilities?open_at=2026-10-05T10:30&latitude=35.681236&longitude=139.767125&radius=1000
GET /api/v1/medical-facilities?open_at=2026-10-05T08:30&travel=walk&wait=30&latitude=35.681236&longitude=139.767125&radius=2000
GET /api/v1/holidays?from=2026-01-01&to=2026-12-31
```

### 駅の近くの施設

`GET /api/v1/stations?name=春日` で駅の位置を調べ、その `latitude`・`longitude` を一覧APIに渡すと、駅の近くの施設を検索できます。

- 末尾の「駅」の有無、全角半角、「ヶ」と「ケ」の違いは区別しません。一致する駅がなければ、その語で始まる駅を名前の短い順に返します（最大20件）。
- 複数の路線が乗り入れる駅は1件にまとめ、`lines` に路線を並べます。同じ名前の駅が各地にあるときは、`prefecture`・`municipality` と路線で見分けます（`prefecture_code` で絞り込めます）。
- `prefecture`・`municipality` は駅の近く（約3km以内）の施設から判定したもので、境界の近くでは隣の市区町村になることがあります。

```http
GET /api/v1/stations?name=春日&prefecture_code=13
GET /api/v1/medical-facilities?latitude=35.709235&longitude=139.75251&radius=500&open_at=2026-11-14T15:00
```

### AI から使う（MCP）

`/mcp` は [MCP](https://modelcontextprotocol.io/)（Streamable HTTP）のサーバーです。Claude Desktop や Claude Code などに追加すると、「春日駅の近くで土曜の15時に開いている皮膚科は？」のような質問に、AI がこの API で施設を探して答えます。認証は不要で、読み取り専用です（IP アドレスごとに1分30回まで。`MCP_RATE_LIMIT_PER_MINUTE`）。

```bash
claude mcp add --transport http medical-facility https://<ホスト>/mcp
```

| ツール | 内容 |
|---|---|
| `find_stations` | 駅名から駅の位置を調べる（`/api/v1/stations`） |
| `search_facilities` | 指定中の施設を、場所・診療科・施設種別・受付中の日時で探す（`/api/v1/medical-facilities` を AI 向けに項目を絞って返す。1ページ最大20件、半径最大10km） |
| `get_facility` | 施設の詳細と診療時間・定休日（`/api/v1/medical-facilities/{id}` と `/opening-hours`） |

- ツールは API のコントローラーを同じプロセスで呼ぶため、検索の条件・検証・結果は API と同じです。
- サーバーの説明（instructions）で、データが最新とは限らないこと、受診前に施設へ確かめること、病状の判断はしないこと、出典を示すことを AI に伝えています。

### 施設数の集計

絞り込んだ施設を、月・市区町村・診療科目ごとに数えます。絞り込みの条件は一覧APIと同じです（`prefecture_code`・`municipality_code`・`institution_type`・`status`・`department_category`・`designation_reason`・`designated_from` / `designated_to`・`e_prescription`）。

```http
GET /api/v1/stats/facilities?group_by=month&designation_reason=新規&designated_from=2025-10-01&designated_to=2026-09-30&prefecture_code=13
```

```jsonc
{
  "data": [
    { "key": "2025-10", "label": "2025年10月", "count": 92 },
    { "key": "2025-11", "label": "2025年11月", "count": 87 }
    // …期間内のすべての月
  ],
  "meta": { "total": 926, "group_by": "month", "attribution": { /* 出典 */ } }
}
```

- **`group_by`**: `month`（指定年月日の月。`designated_from` / `designated_to` が必須で60か月まで、施設のない月は0）、`municipality`（市区町村コード。判定できない施設は `key` が null）、`department_category`（診療科目のコード）。`month` 以外は件数の多い順です。
- **新規開業の数え方**: `designation_reason=新規` と指定年月日の期間を組み合わせます。保険医療機関の指定は6年ごとに更新されますが、指定年月日は最初の指定日のままです。
- **診療科目**: 1つの施設が複数の診療科目に数えられるため、`count` の合計は `meta.total`（絞り込んだ施設数）と一致しません。
- **人口あたりの件数**: `municipality` のときは、各市区町村の人口（総務省「住民基本台帳に基づく人口」、`meta.population_as_of` 時点）と、人口1万人あたりの件数（`count_per_10k`）も返します。住民登録上の人口のため、昼間人口の多い都心部（千代田区など）や人口の少ない町村では極端な値になります。ほかの `group_by` では null です。
- **キャッシュ**: データは1日1回しか変わらないため、結果をサーバー側で1時間キャッシュし、`Cache-Control: public, max-age=3600` を付けて返します。取込の直後は、最大1時間前の集計が返ることがあります。

### 新規・廃止の集計

変化の一覧と同じ記録（公開データ間で検知した新規・廃止）を、月・市区町村ごとに数えます。地域の開業と廃業の推移を比べるためのものです。

```http
GET /api/v1/stats/facility-events?group_by=month&event_type=2&occurred_from=2025-11-01&occurred_to=2026-10-31&prefecture_code=13
```

- **`event_type`**（必須）: 1（新規）または 2（廃止）。
- **`group_by`**: `month`（変化が載った公開データの月。`occurred_from` / `occurred_to` が必須で60か月まで、変化のない月は0）、`municipality`（施設の市区町村。件数の多い順）。
- **施設の絞り込み**: `prefecture_code`・`municipality_code`・`institution_type`・`department_category` は、施設の現在の内容で判定します。
- 記録は運用を始めてから蓄積されるため、最初の1〜2か月は0件です。レスポンスの形とキャッシュは施設数の集計と同じです。

### 共通

- **仕様書**: 起動後に `/docs/api`（対話的に試せるUI）と `/docs/api.json`（OpenAPI）で確認できます。
- **レート制限**: IPアドレスごとに1分あたり60回です（`API_RATE_LIMIT_PER_MINUTE` で変更可）。集計API は、新しい条件で集計し直す呼び出しだけをさらに1分あたり30回に制限します（1時間キャッシュされた結果は数えません。`STATS_COMPUTATIONS_PER_MINUTE` で変更可）。
- **出典表示**: すべてのレスポンスの `meta.attribution` に、データの出典・利用条件（PDL1.0）・免責を含めています（後述の「データの出典・利用条件」を参照）。

## データの取得・更新の仕組み

```
05:00  rhb:download   各局の一覧ページを確認し、新しい版のファイル（xlsx / zip）だけを保存
05:30  rhb:import     局×カテゴリ（医科・歯科・薬局）ごとの取込ジョブをバッチでキューに投入
          ↓ キューワーカー
       ImportRhbFacilityListJob
          1. ファイルを展開し、行を読み取って施設データに変換（Import 層）
          2. 施設ごとに新規作成 / 変更検出 / 再開を判定して保存し、イベントを記録（Sync 層）
          3. 今回のデータに載っていない施設を「廃止」にする（廃止検知）
毎月2日 04:30  medical-info-net:import  医療情報ネットの座標・診療時間・休診日を取り込む（年2回の更新時だけ）
毎月4日 04:50  holidays:import  内閣府の祝日一覧を取り込む（翌年分は例年2月ごろに追加される）
毎週土曜 04:20  e-prescriptions:import  厚生労働省の電子処方箋の対応施設リストを取り込む（毎週金曜の更新の翌朝）
06:30  facilities:geocode  新規・移転した施設の座標を住所から求める（アドレス・ベース・レジストリ）
06:50  facilities:assign-opening-hours  施設を医療情報ネットと照合し、受付中の判定用の時間帯を作る（施設・医療情報ネットが変わったときだけ）
07:00  rhb:status     すべての局・カテゴリが取込済みで最新かを確認
07:10  rhb:export     一括ダウンロードのファイルを作成（データが変わったときだけ）
```

- **取込済みはスキップ**: 取込済みのデータは翌日以降スキップします。パーサー変更時などは `rhb:import --force` で再取込できます。
- **行単位の失敗**: 1行の読み取りや保存に失敗しても、他の行の取込は続けます。その施設は廃止扱いにせず（どの施設の行か分からないときは、その都道府県の廃止を保留し）、ジョブを失敗として記録し、翌日に自動で再試行します。読み取れない行が10件を超えたときは、ファイルの形式の変更を疑い、取込を止めます（対処は [DEPLOY.md](DEPLOY.md) の「監視」）。
- **大量の廃止の保留**: ある都道府県の同じ種別で、10件を超え、かつ5%を超える施設が一度に消えたときは、ファイルの欠落を疑い、その分の廃止を記録しません。ジョブを失敗として記録し、翌日に自動で再試行します（対処は [DEPLOY.md](DEPLOY.md) の「監視」）。
- **監視**: 取得の失敗（局のサイトの構造変更を含む）と、取込の失敗・データの更新停止を、[healthchecks.io](https://healthchecks.io/) 経由で通知します（設定は [DEPLOY.md](DEPLOY.md) の「監視」）。
- **座標**: デジタル庁のアドレス・ベース・レジストリで、住居（〇番〇号）・街区・地番・町丁目の順に、求められる最も細かい位置を使います。町丁目までしか求められない施設は、厚生労働省「医療情報ネット」のオープンデータに同じ施設があればその座標を、なければ国土交通省「国土数値情報（医療機関）」に同じ所在地の同じ施設があればその位置を使います。精度や出所は施設ごとに `location.level` で返します（方法と実測の精度は [DATABASE.md](DATABASE.md) の「ジオコーディング」）。
- **テーブル設計**: 詳細は [DATABASE.md](DATABASE.md) を参照してください。

```
app/Services/Rhb/
├── Download/   局ごとの一覧ページ解析（LinkResolver）と、ファイル展開（BundleExpander）
├── Import/     xlsx の読み取りと、住所・電話番号・指定履歴・診療科目などの項目変換
└── Sync/       施設データの保存・変更検出と、廃止検知
```

### 取り扱う範囲の設定

全国のデータが必要ない場合は、`.env` で取り扱う都道府県とカテゴリを絞れます。範囲外のデータは取得も保存もしません。都道府県はどの組み合わせでも指定できます（離れた県どうしでも可）。

```dotenv
RHB_PREFECTURES=02,39      # 都道府県コード（カンマ区切り、空なら全国）
RHB_CATEGORIES=pharmacy    # medical / dental / pharmacy（カンマ区切り、空なら全カテゴリ）
```

- 見に行く地方厚生局は、指定した都道府県から自動で決まります（例: `02,39` なら東北と四国だけ）。
- 多くの局は全県分を1つのファイルにまとめて公開しているため、対象の局のファイルは取得しますが、取り込むのは指定した県だけです。九州厚生局は県ごとのファイルなので、範囲外の県は取得もしません。
- カテゴリは九州以外ではファイルの単位なので、範囲外のカテゴリは取得しません。
- `rhb:status`（監視）、`/api/v1/options` の選択肢、出典表示（`meta.attribution.sources`）も、範囲内のものだけになります。
- あとから県を追加した場合、その県の既存の施設は「新規」ではなく「初回取込」として記録されます。
- 範囲を狭めても、取込済みのデータは自動では削除されません（更新は止まります）。削除するには `rhb:prune` を実行します。

```bash
vendor/bin/sail artisan rhb:prune --dry-run   # 範囲外の施設・変更履歴・ダウンロードの件数を表示
vendor/bin/sail artisan rhb:prune             # 確認のうえ削除（--force で確認を省略）
```

## セットアップ（ローカル開発）

Docker が必要です。

```bash
git clone https://github.com/TomonoriYoshida/medical-facility-master-api-laravel.git
cd medical-facility-master-api-laravel
cp .env.example .env

# Composer 依存のインストール（ホストに PHP / Composer がなくても可）
docker run --rm -u "$(id -u):$(id -g)" -v "$(pwd):/app" -w /app composer:2 install --ignore-platform-reqs

vendor/bin/sail up -d
vendor/bin/sail artisan key:generate
vendor/bin/sail artisan migrate --seed   # 異体字マスタ（kanji_variants）の投入を含む
```

データを取り込みます。取込はキューで実行されるので、別のターミナルでワーカーを起動してから実行してください。

```bash
vendor/bin/sail artisan queue:work                  # 別ターミナル

vendor/bin/sail artisan rhb:download                # 全局の最新ファイルを取得
vendor/bin/sail artisan rhb:import --wait           # 取込（完了まで待機して結果を表示）
```

- `--bureau=hokkaido` のように局を指定すると、その局だけを処理できます（局キーは [config/rhb.php](config/rhb.php) を参照）。
- このリポジトリをもとに自分の環境で運用する場合は、`rhb:download` が送る User-Agent（[DownloadRhbDatasets.php](app/Console/Commands/DownloadRhbDatasets.php) の `USER_AGENT`）を、自分の連絡先に書き換えてください。各局のサーバーからは、このリポジトリからのアクセスとして見えるためです。
- 全局の初回取込には時間がかかります（目安: 約230行/秒）。

起動後は次の URL で確認できます。
- API: http://localhost:8000/api/v1/medical-facilities
- 仕様書: http://localhost:8000/docs/api

### 定期実行とキューワーカー

毎日のダウンロード（05:00）と取込（05:30）などの定期実行をローカルでも動かす場合は、`.env` に次の1行を追加して起動し直してください。定期実行用の `scheduler` と、取込ジョブを処理する `queue` のコンテナが一緒に起動し、Docker を再起動しても自動で立ち上がります。

```bash
# .env
COMPOSE_PROFILES=background
```

```bash
vendor/bin/sail up -d
vendor/bin/sail logs -f scheduler queue   # 動作の確認
```

既定では起動しません（clone しただけの環境で、各局のサイトへの定期アクセスが始まらないようにするため）。止めるときは `.env` の行を消して `vendor/bin/sail stop scheduler queue` を実行してください。

## 本番デプロイ

サーバー1台に Docker Compose で構築します（FrankenPHP による HTTPS の自動化、キューワーカー、スケジューラ、MySQL を含む）。手順は [DEPLOY.md](DEPLOY.md) を参照してください。

## テスト

```bash
vendor/bin/sail artisan test --compact
vendor/bin/sail bin pint          # コード整形
vendor/bin/sail php vendor/bin/phpstan analyse --memory-limit=1G   # 静的解析（Larastan、設定は phpstan.neon）
```

プルリクエストでは、GitHub Actions がこの3つ（Pint / PHPStan / PHPUnit）を実行します。

局ごとのリゾルバは、実際の一覧ページの HTML をフィクスチャ（`tests/Fixtures/`）にしてテストしています。

## データの出典・利用条件

本APIのデータは、各地方厚生局が公開する「保険医療機関・保険薬局の指定一覧」を加工して作成しています。
元データは[公共データ利用規約（第1.0版）](https://www.digital.go.jp/resources/open_data/public_data_license_v1.0)（PDL1.0）に準拠して公開されています。
**本APIが返すデータも、同じくPDL1.0に準拠して提供します。** 商用・非商用を問わず利用できますが、次の点を守ってください。

1. **出典を記載する**: 例）出典：各地方厚生局「保険医療機関・保険薬局の指定一覧」
2. **加工したことを記載する**: 例）各地方厚生局「保険医療機関・保険薬局の指定一覧」を加工して作成
3. **国（厚生労働省・地方厚生局）が作成したかのような形で公表・利用しない**

各局の出典URLは、すべてのレスポンスの `meta.attribution.sources` に含めています。

市区町村（`municipality`）と座標（`location`）は、デジタル庁の[アドレス・ベース・レジストリ](https://www.digital.go.jp/policies/base_registry_address)（CC BY 4.0）を加工して作成しています。出典は `meta.attribution.address_source` にあります。町丁目までしか求められない施設の座標と、施設の診療時間・休診日・フリガナ（`name_kana`）・ホームページ（`website_url`）は、厚生労働省の[医療情報ネットのオープンデータ](https://www.mhlw.go.jp/stf/seisakunitsuite/bunya/kenkou_iryou/iryou/newpage_43373.html)（PDL1.0）を加工して作成しています（`meta.attribution.medical_info_net_source`）。そのどちらでも町丁目までしか求められない病院・診療所・歯科診療所の座標は、国土交通省の[国土数値情報（医療機関データ）](https://nlftp.mlit.go.jp/ksj/gml/datalist/KsjTmplt-P04-2020.html)（CC BY 4.0）を加工して作成しています（`meta.attribution.national_land_source`）。集計APIの市区町村の人口（`population`）は、総務省の[住民基本台帳に基づく人口、人口動態及び世帯数](https://www.soumu.go.jp/main_sosiki/jichi_gyousei/daityo/jinkou_jinkoudoutai-setaisuu.html)（政府標準利用規約、CC BY 4.0 互換）を加工して作成しています（`meta.attribution.population_source`）。施設の電子処方箋への対応（`e_prescription`）は、厚生労働省の[電子処方せん対応の医療機関・薬局リスト](https://www.mhlw.go.jp/stf/seisakunitsuite/bunya/denshishohousen_taioushisetsu.html)（PDL1.0）を加工して作成しています（`meta.attribution.e_prescription_source`）。祝日（`/api/v1/holidays`、`open_at` の判定）は、内閣府の[「国民の祝日について」](https://www8.cao.go.jp/chosei/shukujitsu/gaiyou.html)の祝日一覧（政府標準利用規約、CC BY 4.0 互換）を加工して作成しています（`meta.attribution.holiday_source`）。駅の位置（`/api/v1/stations`）は、国土交通省の[国土数値情報（鉄道データ）](https://nlftp.mlit.go.jp/ksj/gml/datalist/KsjTmplt-N02-2025.html)（CC BY 4.0）を加工して作成しています（`meta.attribution.station_source`）。

- **免責**: データの正確性・完全性は保証しません。最新かつ正確な情報は、各地方厚生局の公表資料を確認してください。
- **個人名は提供しません**: 元データの開設者名・管理者名は個人名を含むため、APIでは返しません。

詳細は [DATABASE.md の「データの出典・利用条件」](DATABASE.md#データの出典利用条件) を参照してください。

## ライセンス

ソースコードは [MIT License](LICENSE) で公開しています。商用・非商用を問わず、自由に利用・改変・再配布できます。

このリポジトリをもとに開発される場合は、README などに「[Tomonori Yoshida のリポジトリ](https://github.com/TomonoriYoshida/medical-facility-master-api-laravel)をベースに開発」とクレジットを記載していただけると嬉しいです（ライセンス上の義務ではなく、お願いです）。

API が返すデータの利用条件は、ソースコードのライセンスとは別です。前述の「データの出典・利用条件」を参照してください。

### サードパーティのデータ

市区町村の一覧 [database/seeders/data/municipalities.csv](database/seeders/data/municipalities.csv) は、デジタル庁のアドレス・ベース・レジストリ「市区町村マスター」（CC BY 4.0）から廃止済みを除いて作成したものです。

異体字の対応表 [database/seeders/data/itaiji-mapping.csv](database/seeders/data/itaiji-mapping.csv) は、Unicode コンソーシアムの [Unihan データベース](https://www.unicode.org/charts/unihan.html)（`kJapaneseOldVariant` / `kJapaneseNewVariant`）から抽出したデータを含みます。このデータは [Unicode License v3](database/seeders/data/LICENSE-Unicode.txt) に従います。
