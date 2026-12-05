# 守人から千里眼の標準価格索引を公開する

守人の「ノード → 千里眼の標準価格索引」で、会社につき一度「自動発行を有効にする」を押す。各Webが自分のMeilisearchで社内共通読取・商品同期・標準価格発行の3キーを用意する。全Webの業務日、対象件数、内容ハッシュが揃うと価格を公開する。得意先別単価はこの索引に入らない。

## Webを登録する時の準備

1. 守人と千里眼の同じ配備版を、Webプロセスから変更できない専用のCLI配置にも用意する。サービス例の配置先は `/opt/sakemaru-price/<deployment>/insights` と隣の `search`。コード、vendor、.env、bootstrap/cache は配置管理者所有。Webと共有した書込可能なstorage、bootstrap/cache、設定キャッシュ、Composerパスは使わない。サービスの書込は `/var/lib/sakemaru-price/<deployment>` に限定する。各CLI用storage（framework/cache/data、sessions、views、logsを含む）をこの配下に用意する。bootstrap/cacheのパッケージマニフェストは配置時に専用コードツリーで生成する。
2. 守人の通常のmigrationに監視DBの `monitor_price_requests` と `monitor_price_receipts` が加わる。接続は `monitor_store`、実テーブル名は既存の接頭辞設定に従う。千里眼に今回追加するmigrationはない。発行側の業務DB接続は既存の価格表・商品・営業日をSELECTできればよい。
3. 専用非rootユーザー `sakemaru-price` を各Webに用意する。例では `$state=/var/lib/sakemaru-price/<deployment>`。配下の `admin` を当該ユーザー所有0700、`reader` と `product` を当該ユーザー所有2750とする。readerのグループには千里眼のPHPと商品同期の実行者、productのグループには商品同期の実行者を入れる。Webと商品同期は別OSユーザーにする。親ディレクトリには各実行者が通過できる権限を設定する。生成する資格情報ファイルはグループ読取のみ。Webが管理ディレクトリやproductの資格情報を読めず、いずれの配布先にも書けないことを確認する。
4. ノード固有のMeilisearchサービスmasterを既存の秘密管理から `$state/admin/master` に0600で配備する。Webアプリにサービスmasterを設定している場合は切り離してから登録する。ノードの署名秘密鍵は初回だけ生成する。次のコマンドは `sakemaru-price` で実行する。引数は公開鍵の登録用で、秘密値を表示しない。

```sh
php -r '$f=$argv[1]; umask(0077); if (!is_file($f)) { $h=fopen($f,"x"); if (!$h) exit(1); fwrite($h,base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()))); fclose($h); } echo base64_encode(sodium_crypto_sign_publickey_from_secretkey(base64_decode(trim(file_get_contents($f)),true))),PHP_EOL;' "$state/admin/identity"
```

5. 守人のWebと専用CLIに同じ `MONITOR_DEPLOYMENT_ID`、`MONITOR_PRICE_CLIENT_ID`（華は6）、`MONITOR_PRICE_WEB_KEYS` を設定する。最後の値は `{"hana-prod-1":"<Web1公開鍵>","hana-prod-2":"<Web2公開鍵>"}` のJSON。有効なwebロールの全ノード登録と一致させる。操作担当は `INSIGHTS_ALLOWED_EMAILS` と既存 `MONITOR_MANAGERS` のSEARCH権限で指定する。通常の監視閲覧者は発行を操作できない。
6. 千里眼のWeb・商品同期・専用CLIで `SENRIGAN_MANAGED_PRICE_DIR` を同じ `$state` にする。専用CLIの `SMART_SEARCH_HANA_CLIENT_ID`、Scoutの接続先と索引接頭辞、`SEARCH_SYNC_HOST` は同じWebの稼働設定と揃える。Meiliはloopbackの1.41.0。既に使っている限定キーは稼働設定経由で照合する。管理用の3キーを.envへ手入力する必要はない。CLI配置の千里眼.envのほか、`$state/admin/search.env`（0600、dotenv形式）で千里眼CLI専用の `LARAVEL_STORAGE_PATH` 等を指定できる。親プロセスの守人.envは子に引き継がない。両アプリの配置設定変更後は、それぞれ通常の手順で設定キャッシュを更新する。
7. 同梱の `deploy/monitoring/sakemaru-monitor-prices@.service` と同名timerを各Webに配備する。`/etc/sakemaru-price/<deployment>/agent.env` にサービス用の固定値を置く。以下はWeb 1の例。Web 2ではノードコードを変える。守人CLIの.envには上記の監視DB・会社・Web登録設定を配備する。

```ini
MONITOR_DEPLOYMENT_ID=hana-production
MONITOR_NODE_CODE=hana-prod-1
MONITOR_PRICE_AGENT_DIR=/var/lib/sakemaru-price/hana-production/admin
MONITOR_PRICE_SEARCH_ARTISAN=/opt/sakemaru-price/hana-production/search/artisan
LARAVEL_STORAGE_PATH=/var/lib/sakemaru-price/hana-production/insights-storage
```

サービスを登録したら `systemctl enable --now sakemaru-monitor-prices@hana-production.timer`。個別の手動実行は同サービスの `systemctl start` を使う。価格索引の初回公開は守人からの有効化要求を待つ。この操作は会社単位で、ホスト名やコマンドをブラウザから指定する入力欄はない。

## 公開状態と障害時の見方

- 「キーの権限監査で停止」は、旧管理キー・ワイルドカードなどが保護対象にアクセスできる場合を含む。既存商品検索の切替に使用する限定読取・同期キーが各Webに配布されたことと旧キーの依存先を確認し、旧キー変更は別途実施する。自動処理は既存キーを削除しない。次回の監査で条件が整えば発行を再開する。
- 「発行済・全Webの一致待ち」では価格の公開準備中。ローカルの価格ステージに構築し、検証後に価格索引だけを入れ替える。同一の業務日・取得日は冪等。日付が進めば次回実行で更新する。日次切替中など現行索引と合意版が異なる場合、公開価格APIは503を返す。全台の署名が揃い、業務日が同じで内容ハッシュだけが違う場合は価格だけを自動再構築する。同じ不一致が続く間、各Webで10分間隔・最大3回、収束しない場合は「内容不一致・要確認」と表示する。価格元データを確認し、守人で停止・再有効化すると新しい要求で再試行できる。同一版が揃った後の復帰目安は2周期＋処理時間。通常商品検索は独立して利用できる。
- ノードの照合は2分周期、署名は発行から10分まで。価格公開停止やノード停止は遅くともリース失効で反映する。初回の要求が24時間以内に成立しなければ、守人で再有効化する。個々のWebの監査・構築エラーや内容不一致が続く間は全社完了と扱わない。
- ノード交換・増減では停止後に公開鍵、Web登録、各配置設定を揃えて再有効化する。ノードの連番を失った場合は新しいノード鍵を登録する。秘密鍵・ローカル連番のコピーによるノード複製は行わない。
- 監視DBは管理要求の信頼境界であり、管理操作記録も同じDBにある。各Webの準備完了記録はノード別の署名を検証する。価格用の秘密値は監視DB・画面・コマンド出力に格納しない。

常駐のキューワーカーやOctaneを利用する配置では、Web構成変更・キー交代時に該当ワーカーを通常の手順で再起動する。商品同期は専用OSユーザーで既存の sync:searchable-items 系を実行する。標準価格の停止・監査エラー時にも商品同期は継続する。
