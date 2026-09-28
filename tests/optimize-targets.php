<?php
/**
 * 選択された項目の親子の整理（TNBU_Utilities::optimize_targets_by_parent()）
 *
 * 親と子を両方選んだら、子は親の走査に含まれるので落とす。残すと子のファイルを二重に数えて二重に走査する。
 * 画面は親を選ぶと子を外して送るが、親と子が両方届いても1回で済むことを確かめる。並び順は約束に含めない
 */
require_once __DIR__ . '/lib.php';

$cases = array(
	'親と子を選ぶと、親だけ残る'                         => array( array( 'uploads', 'uploads/2019' ), array( 'uploads' ) ),
	'子を先に渡しても、親だけ残る'                       => array( array( 'uploads/2019', 'uploads' ), array( 'uploads' ) ),
	'孫も落ち、名前の前方が同じだけの隣（abとa）は残る' => array( array( 'uploads/a', 'uploads/a/b/c', 'uploads/ab' ), array( 'uploads/a', 'uploads/ab' ) ),
	'親子でない項目はすべて残る'                         => array( array( 'uploads/a', 'uploads/b' ), array( 'uploads/a', 'uploads/b' ) ),
);

foreach ( $cases as $label => $case ) {
	list( $targets, $expected ) = $case;
	$actual = TNBU_Utilities::optimize_targets_by_parent( $targets );
	sort( $actual );
	tnbu_check( $label, $expected === $actual, implode( ', ', $actual ) );
}

tnbu_finish();
