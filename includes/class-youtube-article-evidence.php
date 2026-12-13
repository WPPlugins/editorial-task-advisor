<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/** YouTube candidate/reuse evidence attached to Article Artifact context. */
final class YouTube_Article_Evidence {
	const VERSION = 'youtube-article-evidence-v1';
	const META_KEY = '_marr_youtube_evidence_v1';
	const MAX_ROWS = 30;

	public static function snapshot( $post_id ) {
		$post_id = absint( $post_id );
		$embedded = array();
		$post = $post_id > 0 ? get_post( $post_id ) : null;
		if ( $post ) {
			$embedded = self::extract_from_text( (string) $post->post_content );
		}
		$rows = $post_id > 0 ? get_post_meta( $post_id, self::META_KEY, true ) : array();
		$rows = is_array( $rows ) ? array_values( array_filter( $rows, 'is_array' ) ) : array();
		return array(
			'evidence_version'=>self::VERSION,
			'post_id'=>$post_id,
			'embedded'=>$embedded,
			'candidates'=>$rows,
			'has_reuse_evidence'=>!empty($embedded)||!empty($rows),
			'owns_profile'=>false,
		);
	}

	public static function extract_from_text( $text ) {
		preg_match_all('~https?://(?:www\.)?(?:youtube\.com/(?:watch\?[^\s"\'<>]*v=|shorts/|embed/)|youtu\.be/)([A-Za-z0-9_-]{11})[^\s"\'<>]*~i',(string)$text,$matches,PREG_SET_ORDER);
		$out=array(); foreach($matches as $m){$id=(string)$m[1]; $out[$id]=array('video_id'=>$id,'url'=>'https://www.youtube.com/watch?v='.$id,'intent'=>'embedded','source'=>'post_content');}
		return array_values($out);
	}

}
