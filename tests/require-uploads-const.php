<?php
// アップロード先をUPLOADS定数で変える（wp --requireで使う）。ABSPATHからの相対パス
// /var/www/html/tnbutest-uploads-linkは、verify.shがwp-contentの外へ張るリンク
define( 'UPLOADS', 'tnbutest-uploads-link' );
