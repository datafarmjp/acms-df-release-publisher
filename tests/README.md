# 告知作成の回帰テスト

```sh
ddev exec env DF_PLUGIN_TEST_DDEV=1 php web/extension/plugins/DF_ReleasePublisher/tests/publish-integration.php
```

- 記事・本文・タグ・非空の識別フィールド・全文検索の保存と再送時の既存記事返却。
- 各テーブルのINSERTをDBトリガーで失敗させ、全関連データのロールバックとロック解放を確認。
- 同一リリースを独立したPHPプロセス・DB接続から同時実行し、作成1件・既存1件になることを確認。
- 別バージョンの並行処理、5秒のロックタイムアウト、再試行。
- 現行CMSのUUID本文IDと、テスト用に構成した旧整数IDスキーマの両方。

DDEVプロジェクトルートで実行します。隣接する `_shared/tests/support/isolated-cms.php` を使用し、PHP 8.4 / MariaDB 11.8 の一時DBにテーブル定義だけを複製します。外部フィードは一時JSONに置き換え、公開先にアクセスしません。DBトリガー・スキーマ変更は一時DBだけに適用され、終了時に削除されます。

画面からの操作、HTTP認証・Webhookルーティング、本番反映はこのテストの対象外です。旧CMS全体を起動する互換性試験ではなく、本文ID形式の互換性試験です。

## 第1段階の追加確認（2026-09-07）

各保存段階でDBラッパーから例外を投げる場合も追加し、ロールバック・エラー返却・ロック解放を確認します。DBトリガーによるfalse戻り値の試験も維持しています。

製品別の実行（共通テストを含む）:

```sh
ddev exec env DF_PLUGIN_TEST_DDEV=1 php web/extension/plugins/_shared/tests/run-bugfix-regressions.php --plugin=DF_ReleasePublisher
```

管理画面の設定保存・JSON取得・作成・再実行と、実HTTPのWebhook試験は`../../_shared/tests/support/README.md`を参照してください。CLIの`publish-integration.php`だけでは画面確認済みになりません。

## 第2段階

`input-failures-integration.php`：実DBで不正投稿先・カテゴリー不一致・取得/JSON解析失敗・複数製品の作成/既存/失敗混在を検証。第1段階の同時実行・障害テストも維持。

固定コピーと分離環境の準備、ZIP更新試験、後片付けは [共通手順](../../_shared/tests/support/STAGE2.md) を参照。通常テストは共通実行器の `--plugin=DF_ReleasePublisher` で実行する。HTTP試験は別コマンド。失敗・未検証を残したまま検証完了にしない。
