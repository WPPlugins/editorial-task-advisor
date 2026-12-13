<?php
namespace MARR;
if (!defined('ABSPATH')) { exit; }

/** Per-approval display choices; normalization and block transforms never write. */
final class Article_Presentation {
    const VERSION = 'aed-article-presentation-v1';
    public static function defaults() {
        return array('schema'=>self::VERSION,'sentence_breaks'=>false,'sentence_break_style'=>'br','paragraph_target_chars'=>0,'heading_levels'=>array('h2'=>true,'h3'=>true,'h4'=>true),'balloons'=>array('enabled'=>false,'style'=>'auto','speaker_name'=>'','side'=>'left','icon_media_id'=>0,'spec'=>''),'tables_enabled'=>false,'charts_enabled'=>false,'instructions'=>'');
    }
    private static function error($code) { return new \WP_Error('marr_presentation_'.$code,'記事の表示設定の形式を確認できません。'); }
    private static function length($text) { return function_exists('mb_strlen')?mb_strlen($text,'UTF-8'):preg_match_all('/./us',$text); }
    private static function text($text,$limit) { return is_string($text)&&preg_match('//u',$text)===1&&!preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$text)&&self::length($text)<=$limit; }
    public static function normalize_rules(array $input) {
        $d=self::defaults();if(array_diff(array_keys($input),array_merge(array_keys($d),array('style_inheritance')))){return self::error('keys');}
        if(array_key_exists('schema',$input)&&$input['schema']!==self::VERSION){return self::error('schema');}
        foreach(array('heading_levels','balloons')as$key){if(array_key_exists($key,$input)&&(!is_array($input[$key])||array_diff(array_keys($input[$key]),array_keys($d[$key])))){return self::error($key);}}
        $r=array_replace_recursive($d,$input);
        foreach(array('sentence_breaks','tables_enabled','charts_enabled')as$key){if(!is_bool($r[$key])){return self::error($key);}}
        if(!in_array($r['sentence_break_style'],array('br','paragraph'),true)||!is_int($r['paragraph_target_chars'])||($r['paragraph_target_chars']!==0&&($r['paragraph_target_chars']<40||$r['paragraph_target_chars']>1000))){return self::error('paragraph');}
        foreach($r['heading_levels']as$value){if(!is_bool($value)){return self::error('heading_levels');}}
        $b=$r['balloons'];if(!is_bool($b['enabled'])||!in_array($b['style'],array('auto','quote','swell'),true)||!in_array($b['side'],array('left','right'),true)||!is_int($b['icon_media_id'])||$b['icon_media_id']<0||!self::text($b['speaker_name'],80)||!self::text($b['spec'],6000)||!self::text($r['instructions'],6000)){return self::error('balloons_or_instructions');}
        if(array_key_exists('style_inheritance',$input)){
            $style=$input['style_inheritance'];$base=array('faq'=>'inherit','list_boxes'=>'inherit','sample_post_id'=>0);
            if(!is_array($style)||array_diff(array_keys($style),array_keys($base))){return self::error('style_inheritance');}
            $style=array_replace($base,$style);
            if(!in_array($style['faq'],array('inherit','core'),true)||!in_array($style['list_boxes'],array('inherit','plain'),true)||!is_int($style['sample_post_id'])||$style['sample_post_id']<0){return self::error('style_inheritance');}
            $r['style_inheritance']=$style;
        }
        return $r;
    }
    public static function warning($code,$message) { return array('code'=>$code,'message'=>$message); }
    /** Optional choices never add keys to an older frozen v1 rules dictionary. */
    public static function style_choices(array $rules) {
        return array_replace(array('faq'=>'inherit','list_boxes'=>'inherit','sample_post_id'=>0),(array)($rules['style_inheritance']??array()));
    }
    public static function style_state(array $rules) {
        $state=array('active'=>false,'profile'=>array(),'context'=>array(),'warnings'=>array());$choices=self::style_choices($rules);
        if(class_exists(Article_Style_Profile::class)&&is_callable(array(Editor_Adapter::class,'article_style_profile'))){
            try{$read=Editor_Adapter::article_style_profile($rules);if(is_array($read)&&is_array($read['profile']??null)&&is_array($read['context']??null)){$state=array('active'=>true,'profile'=>$read['profile'],'context'=>$read['context'],'warnings'=>is_array($read['warnings']??null)?$read['warnings']:array());}else{$state['warnings'][]=self::warning('site_style_unavailable','サイトの表示形式を取得できなかったため、標準ブロックで原稿を保持しました。');}}
            catch(\Throwable $e){$state['warnings'][]=self::warning('site_style_unavailable','サイトの表示形式を取得できなかったため、標準ブロックで原稿を保持しました。');}
        }
        else{$state['warnings'][]=self::warning('site_style_unavailable','サイトの表示形式を取得できなかったため、標準ブロックで原稿を保持しました。');}
        $state['context']['faq_style']=$choices['faq'];$state['context']['list_style']=$choices['list_boxes'];
        if($choices['sample_post_id']>0){$state['context']['preferred_post_id']=$choices['sample_post_id'];}
        $state['context']['heading_levels']=$rules['heading_levels']??self::defaults()['heading_levels'];$state['context']['rules']=$rules;
        return $state;
    }
    private static function style_text($html) { return (string)preg_replace('/[\p{Z}\s]+/u','',html_entity_decode(wp_strip_all_tags((string)$html),ENT_QUOTES|ENT_HTML5,'UTF-8')); }
    private static function style_names(array $blocks) {
        $out=array();foreach($blocks as$b){if(is_string($b['blockName']??null)){$out[]=$b['blockName'];}$out=array_merge($out,self::style_names((array)($b['innerBlocks']??array())));}return$out;
    }
    private static function style_registered($name,array $context) {
        if(array_key_exists('registered_blocks',$context)){$r=$context['registered_blocks'];return is_array($r)&&(in_array($name,$r,true)||(array_key_exists($name,$r)&&($r[$name]===true||is_array($r[$name])||is_object($r[$name]))));}
        return class_exists('WP_Block_Type_Registry')&&\WP_Block_Type_Registry::get_instance()->is_registered($name);
    }
    private static function style_fragment_valid($html,array $context) {
        if(!is_string($html)||$html===''||strlen($html)>1048576){return false;}$blocks=parse_blocks($html);$names=self::style_names($blocks);
        if(!$names||serialize_blocks($blocks)!==$html){return false;}foreach($names as$name){if(!self::style_registered($name,$context)){return false;}}
        if(function_exists('wp_filter_post_kses')){$stored=wp_unslash(wp_filter_post_kses(wp_slash($html)));if(self::style_equivalence_key($html)!==self::style_equivalence_key($stored)){return false;}}
        return true;
    }
    private static function style_anchor_url($tag) {
        if(!preg_match('~\bhref\s*=\s*(?:(["\'])(.*?)\1|([^\s"\'=<>`]+))~isu',(string)$tag,$m)){return null;}
        return html_entity_decode((string)(isset($m[2])&&$m[2]!==''?$m[2]:($m[3]??'')),ENT_QUOTES|ENT_HTML5,'UTF-8');
    }
    private static function style_hrefs($html) {
        $out=array();if(preg_match_all('~<a\b[^>]*>~isu',(string)$html,$matches)){foreach($matches[0]as$tag){$url=self::style_anchor_url($tag);if(null!==$url){$out[]=$url;}}}return$out;
    }
    private static function safe_faq_items(array $items,array $allowed_urls,array &$warnings) {
        $allowed=array();foreach($allowed_urls as$url){if(is_string($url)){$key=Content::normalized_url_key($url);if($key!==''){$allowed[$key]=true;}}}$out=array();
        foreach($items as$item){
            $answer=self::inline((string)($item['answer_html']??''));
            if(function_exists('force_balance_tags')){$answer=force_balance_tags($answer);}
            $answer=preg_replace_callback('~<a\b[^>]*>.*?</a\s*>~isu',static function($m)use($allowed,$allowed_urls,&$warnings){
                $url=self::style_anchor_url($m[0]);$key=null!==$url?Content::normalized_url_key($url):'';
                if($url!==null&&$key!==''&&isset($allowed[$key])&&Content::is_public_http_url($url)){$safe=Content::sanitize_inline($m[0],$allowed_urls);if(!is_wp_error($safe)){return$safe;}}
                $warnings[]=self::warning('faq_unapproved_link_removed','承認されていないリンク先だけを外し、リンクの文章は保持しました。');return preg_replace('~</?a\b[^>]*>~isu','',$m[0]);
            },$answer);
            // If a malformed opener survived balancing, remove its link only.
            if(preg_match_all('~<a\b[^>]*>~isu',$answer,$openers)){foreach($openers[0]as$tag){$url=self::style_anchor_url($tag);$key=null!==$url?Content::normalized_url_key($url):'';if($url===null||$key===''||!isset($allowed[$key])||!Content::is_public_http_url($url)){$answer=str_replace($tag,'',$answer);$warnings[]=self::warning('faq_unapproved_link_removed','承認されていないリンク先だけを外し、リンクの文章は保持しました。');}}}
            $copy=$item;$copy['answer_html']=$answer;$out[]=$copy;
        }
        return$out;
    }

    public static function unique_style_warnings(array $warnings) {
        $out=array();$seen=array();foreach($warnings as$warning){$key=wp_json_encode($warning);if(is_string($key)&&!isset($seen[$key])){$seen[$key]=true;$out[]=$warning;}}return$out;
    }
    private static function faq_contains_items($html,array $items) {
        $text=self::style_text($html);$offset=0;
        foreach($items as$item){foreach(array($item['question']??'',$item['answer_html']??'')as$value){$needle=self::style_text($value);if($needle===''){return false;}$at=strpos($text,$needle,$offset);if(false===$at){return false;}$offset=$at+strlen($needle);}}
        $links='';foreach($items as$item){$links.=(string)($item['answer_html']??'');}return self::style_hrefs($html)===self::style_hrefs($links);
    }
    /** Render new Q/A content only; learned examples never supply reader text. */
    public static function render_faq_items(array $items,array $rules,array $allowed_urls=array(),?array $state=null) {
        $state=null===$state?self::style_state($rules):$state;$warnings=$state['warnings'];$context=$state['context'];$context['approved_urls']=$allowed_urls;$items=self::safe_faq_items($items,$allowed_urls,$warnings);
        if($state['active']){
            try{$made=Article_Style_Profile::render_faq($items,$state['profile'],$context);if(is_array($made)&&self::style_fragment_valid($made['html']??null,$context)&&self::faq_contains_items($made['html'],$items)){return array('html'=>$made['html'],'warnings'=>array_merge($warnings,(array)($made['warnings']??array())),'style'=>$made['style']??'inherited','state'=>$state);}}
            catch(\Throwable $e){}
            $warnings[]=self::warning('faq_style_fallback','既存のFAQ形式を安全に反映できなかったため、質問と回答を標準ブロックで保持しました。');
        }
        $blocks=array();foreach($items as$item){$blocks[]=array('type'=>'heading','level'=>3,'html'=>$item['question']);$blocks[]=array('type'=>'paragraph','html'=>$item['answer_html']);}
        $fallback=self::render_blocks($blocks,$rules);if(is_wp_error($fallback)){return$fallback;}
        return array('html'=>$fallback['html'],'warnings'=>array_merge($warnings,$fallback['warnings']),'style'=>'core','state'=>$state);
    }
    /** Keep generated list items and semantic order while reusing wrapper styling. */
    public static function render_inherited_list($html,array $rules,array &$warnings=array(),?array $state=null) {
        $state=null===$state?self::style_state($rules):$state;$warnings=array_merge($warnings,$state['warnings']);
        if(!$state['active']||self::style_choices($rules)['list_boxes']==='plain'){return$html;}
        $parsed=parse_blocks($html);if(count($parsed)!==1||($parsed[0]['blockName']??null)!=='core/list'){return$html;}$original=$parsed[0];
        try{$made=Article_Style_Profile::render_list($original,$state['profile'],$state['context']);$new=is_array($made)?($made['block']??null):null;
            if(is_array($new)){$encoded=serialize_block($new);$stack=array($new);$matched=false;while($stack){$node=array_pop($stack);if(($node['blockName']??null)==='core/list'&&($node['innerBlocks']??array())===($original['innerBlocks']??array())){$same=true;foreach(array('ordered','start','reversed')as$k){if(($node['attrs'][$k]??null)!==($original['attrs'][$k]??null)){$same=false;}}if($same){$matched=true;break;}}foreach((array)($node['innerBlocks']??array())as$child){$stack[]=$child;}}
                if($matched&&self::style_fragment_valid($encoded,$state['context'])){$warnings=array_merge($warnings,(array)($made['warnings']??array()));return$encoded;}}
        }catch(\Throwable $e){}
        $warnings[]=self::warning('list_style_fallback','箇条書きの囲いを安全に反映できなかったため、内容と順番を保った標準リストにしました。');return$html;
    }
    /** Hash only serializer-approved differences, never reader content changes. */
    public static function style_equivalence_key($content) {
        $content=preg_replace_callback('~\sstyle=(["\'])(.*?)\1~isu',static function($m){$v=trim($m[2]);$v=preg_replace('~;\s*~u',';',$v);return' style='.$m[1].rtrim($v,"; \t\n\r\0\x0B").$m[1];},(string)$content);
        return (string)preg_replace('~\s+/>~u','/>',$content);
    }
    /** Bind styled output to its new fragments, registry and complete reader serialization. */
    public static function validate_style_content($content,array $fragments,array $state,array $protected=array()) {
        $check=(string)$content;foreach($protected as$item){$raw=(string)($item['raw']??'');if($raw!==''){$check=str_replace($raw,'',$check);}}
        $names=self::style_names(parse_blocks($check));if(!$names){return self::error('style_serialization');}
        foreach($names as$name){if(!self::style_registered($name,$state['context'])){return self::error('style_unregistered_block');}}
        $hashes=array();foreach($fragments as$fragment){if(!is_string($fragment)||$fragment===''){continue;}if(!self::style_fragment_valid($fragment,$state['context'])||strpos($content,$fragment)===false){return self::error('style_fragment_missing');}$hashes[]=hash('sha256',self::style_equivalence_key($fragment));}
        $unique=array_values(array_unique($names));sort($unique);
        return array('schema'=>'aed-site-style-validation-v1','storage_equivalence_sha256'=>hash('sha256',self::style_equivalence_key($content)),'fragment_sha256'=>$hashes,'block_names'=>$unique,'block_count'=>count($names),'profile_signature'=>is_string($state['profile']['signature']??null)?$state['profile']['signature']:null,'warnings'=>$state['warnings']);
    }
    public static function validate_style_storage($content,array $metadata,array $protected=array()) {
        if(($metadata['schema']??null)!=='aed-site-style-validation-v1'||!is_string($metadata['storage_equivalence_sha256']??null)||!hash_equals($metadata['storage_equivalence_sha256'],hash('sha256',self::style_equivalence_key($content)))){return self::error('style_storage_identity');}
        $check=(string)$content;foreach($protected as$item){$raw=(string)($item['raw']??'');if($raw!==''){$check=str_replace(self::style_equivalence_key($raw),'',self::style_equivalence_key($check));}}
        $names=array_values(array_unique(self::style_names(parse_blocks($check))));sort($names);if(!$names||$names!==($metadata['block_names']??null)){return self::error('style_storage_blocks');}
        return array('parse_ok'=>true,'editor_provider'=>'site-style-inheritance','block_count'=>$metadata['block_count'],'native_templates'=>$metadata['block_names'],'source_card_count'=>(int)($metadata['source_fragment_count']??0),'site_style_inheritance'=>$metadata);
    }
    private static function plain($html) { return trim((string)preg_replace('/[\p{Z}\s]+/u',' ',html_entity_decode(wp_strip_all_tags((string)$html),ENT_QUOTES|ENT_HTML5,'UTF-8'))); }
    private static function escape($text) { return htmlspecialchars((string)$text,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
    private static function inline($html) { return wp_kses((string)$html,array('a'=>array('href'=>true,'title'=>true,'target'=>true,'rel'=>true),'strong'=>array(),'em'=>array(),'br'=>array(),'code'=>array())); }
    private static function block($name,$html,array $attrs=array(),array $children=array(),?array $parts=null) {
        return serialize_block(array('blockName'=>$name,'attrs'=>$attrs,'innerBlocks'=>$children,'innerHTML'=>$html,'innerContent'=>null===$parts?array($html):$parts));
    }
    public static function apply_blocks(array $blocks,array $input) {
        $r=self::normalize_rules($input);if(is_wp_error($r)){return $r;}$out=array();$warnings=array();$long=0;$demoted=0;
        foreach($blocks as$b){if(!is_array($b)){return self::error('block');}$type=$b['type']??null;
            if($type==='heading'&&empty($r['heading_levels']['h'.(int)($b['level']??0)])){$b=array('type'=>'paragraph','html'=>'<strong>'.self::escape($b['html']??'').'</strong>');$type='paragraph';++$demoted;}
            if($type==='balloon'&&!$r['balloons']['enabled']){$b['type']='paragraph';$type='paragraph';}
            if($type==='paragraph'&&$r['sentence_breaks']&&is_callable(array(Article_Text_Formatter::class,'sentence_fragments'))){
                $parts=Article_Text_Formatter::sentence_fragments((string)($b['html']??''));
                if(count($parts)>64||count($out)+count($parts)>1024){$warnings[]=self::warning('sentence_format_budget','長い段落は原文を保持しました。編集画面で改行を確認してください。');}
                elseif($r['sentence_break_style']==='paragraph'&&count($parts)>1){foreach($parts as$part){$copy=$b;$copy['html']=$part;if($r['paragraph_target_chars']>0&&self::length(self::plain($part))>$r['paragraph_target_chars']){++$long;}$out[]=$copy;}continue;}
                else{$b['html']=implode('<br>',$parts);}
            }
            if($type==='paragraph'&&$r['paragraph_target_chars']>0&&self::length(self::plain($b['html']??''))>$r['paragraph_target_chars']){++$long;}$out[]=$b;
        }
        if($long){$warnings[]=self::warning('paragraph_length_guide',$long.'個の段落が設定した長さの目安を超えています。内容を削らず保持しました。');}
        if($demoted){$warnings[]=self::warning('headings_as_paragraphs','無効にした見出しは本文を残した段落にしました。');}
        $outline=array();foreach($out as$b){if(($b['type']??null)==='heading'){$outline[]=array('level'=>(int)$b['level'],'heading'=>self::plain($b['html']??''));}}
        return array('rules'=>$r,'blocks'=>$out,'warnings'=>$warnings,'outline'=>$outline);
    }
    /** Only enabled new types extend a fresh model contract; absent snapshots stay legacy. */
    public static function extend_block_schema(array $item,array $input) {
        $r=self::normalize_rules($input);if(is_wp_error($r)){return $r;}
        if($r['tables_enabled']){
            $item['properties']['type']['enum'][]='table';$item['required'][]='table';
            $item['properties']['table']=array('type'=>array('object','null'),'additionalProperties'=>false,'required'=>array('caption','columns','rows','source_urls'),'properties'=>array(
                'caption'=>array('type'=>'string','maxLength'=>300),
                'columns'=>array('type'=>'array','minItems'=>1,'maxItems'=>8,'items'=>array('type'=>'string','maxLength'=>120)),
                'rows'=>array('type'=>'array','minItems'=>1,'maxItems'=>40,'items'=>array('type'=>'array','minItems'=>1,'maxItems'=>8,'items'=>array('type'=>'string','maxLength'=>500))),
                'source_urls'=>array('type'=>'array','maxItems'=>8,'items'=>array('type'=>'string'))));
        }
        if($r['charts_enabled']){
            $item['properties']['type']['enum'][]='chart';$item['required'][]='chart';
            $item['properties']['chart']=array('type'=>array('object','null'),'additionalProperties'=>false,'required'=>array('kind','title','unit','points'),'properties'=>array(
                'kind'=>array('type'=>'string','enum'=>array('bar','line')),'title'=>array('type'=>'string','maxLength'=>300),'unit'=>array('type'=>'string','maxLength'=>40),
                'points'=>array('type'=>'array','minItems'=>1,'maxItems'=>12,'items'=>array('type'=>'object','additionalProperties'=>false,'required'=>array('label','value_text','source_url','source_excerpt'),'properties'=>array(
                    'label'=>array('type'=>'string','maxLength'=>120),'value_text'=>array('type'=>'string','maxLength'=>32),'source_url'=>array('type'=>'string'),'source_excerpt'=>array('type'=>'string','maxLength'=>500))))));
        }
        return $item;
    }
    /** Chart numbers need a literal label/value/unit pair in an exact saved excerpt. */
    public static function visual_block(array $block,array $approved_sources,array $allowed_urls) {
        $type=$block['type']??null;
        if($type==='table'){
            $t=$block['table']??null;
            if(!is_array($t)||!self::text($t['caption']??null,300)||!is_array($t['columns']??null)||count($t['columns'])<1||count($t['columns'])>8||!is_array($t['rows']??null)||count($t['rows'])<1||count($t['rows'])>40){return self::error('table');}
            foreach($t['columns']as$cell){if(!self::text($cell,120)){return self::error('table_column');}}
            foreach($t['rows']as$row){if(!is_array($row)||count($row)!==count($t['columns'])){return self::error('table_width');}foreach($row as$cell){if(!self::text($cell,500)){return self::error('table_cell');}}}
            if(!is_array($t['source_urls']??null)||count($t['source_urls'])>8){return self::error('table_sources');}
            foreach($t['source_urls']as$url){if(!is_string($url)||!in_array($url,$allowed_urls,true)){return self::error('table_source');}}
            return array('block'=>array('type'=>'table','table'=>$t),'warnings'=>array(self::warning('table_fact_review','表の事実・比較条件・出典は公開前に確認してください。')));
        }
        $ch=$block['chart']??null;$valid=is_array($ch)&&in_array($ch['kind']??null,array('bar','line'),true)&&self::text($ch['title']??null,300)&&self::text($ch['unit']??null,40)&&is_array($ch['points']??null)&&count($ch['points'])>0&&count($ch['points'])<=12;$points=array();$seen=array();
        if($valid){foreach($ch['points']as$p){
            $label=$p['label']??null;$value=$p['value_text']??null;$url=$p['source_url']??null;$excerpt=$p['source_excerpt']??null;
            if(!self::text($label,120)||$label===''||isset($seen[$label])||!is_string($value)||!preg_match('/^-?(?:0|[1-9][0-9]{0,8})(?:\.[0-9]{1,4})?$/D',$value)||!is_string($url)||!in_array($url,$allowed_urls,true)||!isset($approved_sources[$url])||!self::text($excerpt,500)||$excerpt===''||strpos((string)($approved_sources[$url]['text']??''),$excerpt)===false){$valid=false;break;}
            $pair='~(?<![\p{L}\p{N}])'.preg_quote($label,'~').'\s*[:：,，=]?\s*'.preg_quote($value,'~').'\s*'.preg_quote($ch['unit'],'~').'(?![\p{L}\p{N}.])~u';
            if(!preg_match($pair,$excerpt)){$valid=false;break;}$p['numeric_value']=(float)$value;
            if(!is_finite($p['numeric_value'])){$valid=false;break;}$seen[$label]=true;$points[]=$p;
        }}
        if(!$valid){return array('block'=>array('type'=>'paragraph','html'=>'グラフ用の数値と出典の対応を確認できなかったため、グラフは追加していません。'),'warnings'=>array(self::warning('chart_data_unverified','グラフの数値を推測せず省きました。出典と数値の対応を確認してください。')));}
        $warnings=array(self::warning('chart_fact_review','グラフは保存済み資料の文字列との対応だけを確認しています。意味・単位・比較条件は公開前に確認してください。'));
        if($ch['kind']!=='bar'||min(array_column($points,'numeric_value'))<0){$warnings[]=self::warning('chart_table_fallback','このグラフ形式は、確認した数値を残すデータ表として保存します。');}
        return array('block'=>array('type'=>'chart','chart'=>array('kind'=>$ch['kind'],'title'=>$ch['title'],'unit'=>$ch['unit'],'points'=>$points)),'warnings'=>$warnings);
    }
    private static function table_html(array $t,$bars=false) {
        $head='';foreach($t['columns']as$column){$head.='<th>'.self::escape($column).'</th>';}$rows='';
        foreach($t['rows']as$row){$rows.='<tr>';foreach($row as$i=>$cell){$rows.='<td>'.($bars&&$i===2?$cell:self::escape($cell)).'</td>';}$rows.='</tr>';}
        $html='<figure class="wp-block-table"><table class="has-fixed-layout"><thead><tr>'.$head.'</tr></thead><tbody>'.$rows.'</tbody></table>';
        if($t['caption']!==''){$html.='<figcaption class="wp-element-caption">'.self::escape($t['caption']).'</figcaption>';}$html.='</figure>';
        return self::block('core/table',$html,array('hasFixedLayout'=>true));
    }
    public static function render_block(array $b,array $r,array &$warnings=array()) {
        $type=$b['type']??null;$html=(string)($b['html']??'');
        if($type==='heading'){$n=(int)$b['level'];return self::block('core/heading','<h'.$n.' class="wp-block-heading">'.self::escape($html).'</h'.$n.'>',array('level'=>$n));}
        if($type==='paragraph'){return self::block('core/paragraph','<p>'.self::inline($html).'</p>');}
        if($type==='list'){
            $tag=!empty($b['ordered'])?'ol':'ul';$children=array();$parts=array('<'.$tag.' class="wp-block-list">');$inner='';
            foreach((array)$b['items']as$item){$li='<li>'.self::inline($item).'</li>';$children[]=array('blockName'=>'core/list-item','attrs'=>array(),'innerBlocks'=>array(),'innerHTML'=>$li,'innerContent'=>array($li));$parts[]=null;$inner.=$li;}$parts[]='</'.$tag.'>';
            $list=self::block('core/list','<'.$tag.' class="wp-block-list">'.$inner.'</'.$tag.'>',!empty($b['ordered'])?array('ordered'=>true):array(),$children,$parts);return self::render_inherited_list($list,$r,$warnings);
        }
        if($type==='balloon'&&$r['balloons']['enabled']&&is_callable(array(Editor_Adapter::class,'build_presentation_balloon'))){return Editor_Adapter::build_presentation_balloon(self::inline($html),$r['balloons'],$warnings);}
        if($type==='quote'||$type==='balloon'){$p='<p>'.self::inline($html).'</p>';$child=array('blockName'=>'core/paragraph','attrs'=>array(),'innerBlocks'=>array(),'innerHTML'=>$p,'innerContent'=>array($p));return self::block('core/quote','<blockquote class="wp-block-quote">'.$p.'</blockquote>',array(),array($child),array('<blockquote class="wp-block-quote">',null,'</blockquote>'));}
        if($type==='table'){
            $t=$b['table'];if($r['tables_enabled']){return self::table_html($t);}
            $text=$t['caption'].' '.implode(' / ',$t['columns']).' '.implode(' / ',array_map(static function($row){return implode(' / ',$row);},$t['rows']));
            return self::block('core/paragraph','<p>'.self::escape($text).'</p>');
        }
        if($type==='chart'){
            $ch=$b['chart'];$values=array_map(static function($p){return(float)$p['value_text'];},$ch['points']);$max=$values?max($values):0;
            if(!$r['charts_enabled']&&!$r['tables_enabled']){$parts=array($ch['title']);foreach($ch['points']as$p){$parts[]=$p['label'].': '.$p['value_text'].' '.$ch['unit'];}return self::block('core/paragraph','<p>'.self::escape(implode(' / ',$parts)).'</p>');}
            $bars=$r['charts_enabled']&&$ch['kind']==='bar'&&$values&&min($values)>=0&&$max>0;$rows=array();
            foreach($ch['points']as$p){$row=array($p['label'],$p['value_text'].($ch['unit']!==''?' '.$ch['unit']:''));
                if($bars){$pct=max(0,min(100,100*(float)$p['value_text']/$max));$row[]='<span aria-hidden="true" style="display:block;height:0.8em;background-color:currentColor;width:'.number_format($pct,2,'.','').'%">&#8203;</span>';}$rows[]=$row;}
            $columns=array('項目','値');if($bars){$columns[]='比較（最大値を100%として表示）';}
            return self::table_html(array('caption'=>$ch['title'].($bars?'':'（グラフ表示に代わるデータ表）'),'columns'=>$columns,'rows'=>$rows),$bars);
        }
        return self::error('render_block');
    }
    public static function render_blocks(array $blocks,array $input) {
        $out=self::apply_blocks($blocks,$input);if(is_wp_error($out)){return $out;}$html=array();
        foreach($out['blocks']as$b){$part=self::render_block($b,$out['rules'],$out['warnings']);if(is_wp_error($part)){return $part;}$html[]=$part;}$out['html']=implode("\n\n",$html);
        $names=array();$walk=static function($rows)use(&$walk,&$names){foreach($rows as$row){if(is_string($row['blockName']??null)){$names[]=$row['blockName'];}$walk((array)($row['innerBlocks']??array()));}};$walk(parse_blocks($out['html']));$out['block_names']=array_values(array_unique($names));$out['warnings']=self::unique_style_warnings($out['warnings']);return $out;
    }
    /** Fixed UI samples and preview warnings only; never localize stored article data. */
    private static function preview_text($source) {
        if(is_callable(array(Admin_Legacy_Translator::class,'translate_plugin_value'))){return Admin_Legacy_Translator::translate_plugin_value($source);}
        if(is_callable(array(Admin_UI_Localization::class,'translate_known'))){return Admin_UI_Localization::translate_known($source);}
        return $source;
    }
    /** Fixed fictional example only. Callers cannot submit article HTML or sources. */
    public static function preview_blocks(array $input) {
        $r=self::normalize_rules($input);if(is_wp_error($r)){return $r;}
        $blocks=array(
            array('type'=>'heading','level'=>2,'html'=>self::preview_text('記事の表示プレビュー')),
            array('type'=>'paragraph','html'=>esc_html(self::preview_text('これは表示例です。句点での改行と段落の違いを確認できます。')).'<a href="https://example.invalid/preview">'.esc_html(self::preview_text('リンク内の文。リンクは保持します。')).'</a> <code>code.example/test?a=1.2</code>'),
            array('type'=>'heading','level'=>3,'html'=>self::preview_text('小見出しの表示')),
            array('type'=>'paragraph','html'=>esc_html(self::preview_text('この文章はプレビュー専用です。設定を保存しても、公開記事や保存済みの原稿は変更しません。'))),
            array('type'=>'heading','level'=>4,'html'=>self::preview_text('補足見出し')),
            array('type'=>'balloon','html'=>esc_html(self::preview_text('話し手・向き・既存アイコンの表示例です。')))
        );
        if($r['tables_enabled']){$blocks[]=array('type'=>'table','table'=>array('caption'=>self::preview_text('架空の表示例'),'columns'=>array(self::preview_text('項目'),self::preview_text('説明')),'rows'=>array(array(self::preview_text('表示例A'),self::preview_text('この値は実データではありません。'))),'source_urls'=>array()));}
        if($r['charts_enabled']){$blocks[]=array('type'=>'chart','chart'=>array('kind'=>'bar','title'=>self::preview_text('架空データのプレビュー'),'unit'=>'','points'=>array(array('label'=>self::preview_text('表示例A'),'value_text'=>'10','numeric_value'=>10),array('label'=>self::preview_text('表示例B'),'value_text'=>'20','numeric_value'=>20))));}
        $blocks[]=array('type'=>'list','ordered'=>false,'items'=>array(esc_html(self::preview_text('要点を確認するための表示例')),esc_html(self::preview_text('箇条書きの囲いを確認するための表示例'))));
        $blocks[]=array('type'=>'list','ordered'=>true,'items'=>array(esc_html(self::preview_text('最初の操作の表示例')),esc_html(self::preview_text('次の操作の表示例'))));
        $blocks[]=array('type'=>'heading','level'=>2,'html'=>self::preview_text('FAQの表示プレビュー'));
        $out=self::render_blocks($blocks,$r);if(is_wp_error($out)){return$out;}
        $faq=self::render_faq_items(array(
            array('question'=>self::preview_text('見本の確認で公開記事は変わりますか？'),'answer_html'=>esc_html(self::preview_text('見本の表示だけでは、公開記事や保存済みの原稿を変更しません。'))),
            array('question'=>self::preview_text('見本の確認にAI利用料はかかりますか？'),'answer_html'=>esc_html(self::preview_text('AIによる文章や画像の生成は行わないため、AI利用料は発生しません。')))
        ),$r);if(is_wp_error($faq)){return$faq;}
        $warnings=self::unique_style_warnings(array_merge($out['warnings'],$faq['warnings']));
        foreach($warnings as&$warning){
            if(!is_array($warning)||!is_string($warning['message']??null)){continue;}
            if(($warning['code']??'')==='paragraph_length_guide'&&preg_match('/\A([0-9]+)個の段落が設定した長さの目安を超えています。内容を削らず保持しました。\z/uD',$warning['message'],$count)){
                $warning['message']=sprintf(self::preview_text('%d個の段落が設定した長さの目安を超えています。内容を削らず保持しました。'),(int)$count[1]);
            }else{$warning['message']=self::preview_text($warning['message']);}
        }unset($warning);
        return array('rules'=>$r,'html'=>$out['html']."\n\n".$faq['html'],'warnings'=>$warnings);
    }
}
