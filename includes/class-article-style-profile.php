<?php
namespace MARR;
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Deterministic presentation evidence. Never stores sample article content or writes options. */
final class Article_Style_Profile {
    const VERSION = 'aed-article-style-profile-v1';
    const MAX_EXAMPLES = 200;
    private static function warning( $code ) { return array( 'code'=>$code, 'message'=>'既存記事の装飾を安全に引き継げない部分は、編集できる標準ブロックで保存します。' ); }
    private static function hash( $value ) { return hash( 'sha256', wp_json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ); }
    private static function registered( $name, array $context ) {
        if ( isset( $context['registered_blocks'] ) && is_array( $context['registered_blocks'] ) ) {
            return in_array( $name, $context['registered_blocks'], true ) || ( array_key_exists( $name, $context['registered_blocks'] ) && false !== $context['registered_blocks'][$name] && null !== $context['registered_blocks'][$name] );
        }
        if ( class_exists( '\WP_Block_Type_Registry' ) ) { return \WP_Block_Type_Registry::get_instance()->is_registered( $name ); }
        return in_array( $name, array( 'core/group', 'core/list', 'core/list-item', 'core/heading', 'core/paragraph', 'core/details' ), true );
    }
    private static function classes( $value ) {
        if ( ! is_string( $value ) || strlen( $value ) > 512 ) { return ''; }
        $tokens = preg_split( '/\s+/', trim( $value ) ); $out = array();
        foreach ( $tokens as $token ) {
            if ( '' === $token ) { continue; }
            if ( count( $out ) >= 16 || ! preg_match( '/\A[A-Za-z_-][A-Za-z0-9_-]{0,79}\z/D', $token ) || preg_match( '/(?:[a-f0-9]{24,}|\d{12,})/i', $token ) ) { continue; }
            $out[] = $token;
        }
        return implode( ' ', array_values( array_unique( $out ) ) );
    }
    private static function css_value( $value ) {
        if ( ! is_string( $value ) && ! is_int( $value ) && ! is_float( $value ) ) { return null; }
        $value = trim( (string) $value );
        if ( '' === $value || strlen( $value ) > 128 || preg_match( '/[<>;{}\\\\]|url\s*\(|expression|@import|javascript/i', $value ) ) { return null; }
        return preg_match( '/\A[-#(),.%\w\s|:]+\z/uD', $value ) ? $value : null;
    }
    /** Only presentation attribute names; never source IDs, links, text labels or arbitrary custom attributes. */
    private static function attrs( array $attrs ) {
        $out = array();
        if ( isset( $attrs['className'] ) ) { $v=self::classes($attrs['className']); if(''!==$v){$out['className']=$v;} }
        foreach ( array('align','backgroundColor','textColor','borderColor','fontSize') as $key ) {
            if ( isset($attrs[$key]) && is_string($attrs[$key]) && preg_match('/\A[a-zA-Z0-9_-]{1,80}\z/D',$attrs[$key]) ) {$out[$key]=$attrs[$key];}
        }
        if ( isset($attrs['layout']) && is_array($attrs['layout']) ) {
            $layout=array(); foreach(array('type','orientation','justifyContent','verticalAlignment')as$key){if(isset($attrs['layout'][$key])&&is_string($attrs['layout'][$key])&&preg_match('/\A[a-z-]{1,30}\z/D',$attrs['layout'][$key])){$layout[$key]=$attrs['layout'][$key];}}
            foreach(array('contentSize','wideSize')as$key){if(isset($attrs['layout'][$key])){$v=self::css_value($attrs['layout'][$key]);if(null!==$v){$layout[$key]=$v;}}}
            if($layout){$out['layout']=$layout;}
        }
        if ( isset($attrs['style']) && is_array($attrs['style']) ) {
            $style=array(); $paths=array('border'=>array('color','width','style','radius','top','right','bottom','left'),'color'=>array('background','text'),'spacing'=>array('padding','margin','blockGap'),'typography'=>array('fontSize','lineHeight','fontWeight'));
            foreach($paths as$group=>$keys){if(!is_array($attrs['style'][$group]??null)){continue;}foreach($keys as$key){$value=$attrs['style'][$group][$key]??null;
                if(is_array($value)){foreach(array('top','right','bottom','left','color','width','style')as$side){if(isset($value[$side])){$v=self::css_value($value[$side]);if(null!==$v){$style[$group][$key][$side]=$v;}}}}
                else{$v=self::css_value($value);if(null!==$v){$style[$group][$key]=$v;}}
            }}
            if($style){$out['style']=$style;}
        }
        return $out;
    }
    private static function safe_style( $value ) {
        if(!is_string($value)||strlen($value)>2048){return '';}
        $allowed=array('background','background-color','color','border','border-color','border-style','border-width','border-radius','border-top','border-right','border-bottom','border-left','padding','padding-top','padding-right','padding-bottom','padding-left','margin','margin-top','margin-right','margin-bottom','margin-left','gap','font-size','font-weight','line-height');$out=array();
        foreach(explode(';',$value)as$part){$pair=explode(':',$part,2);if(count($pair)!==2){continue;}$prop=strtolower(trim($pair[0]));$v=self::css_value($pair[1]);if(in_array($prop,$allowed,true)&&null!==$v){$out[]=$prop.':'.$v;}}
        return implode(';',$out);
    }
    /** An empty, noninteractive shell only. No original labels, IDs, URLs, scripts, images or hidden text. */
    private static function shell_part( $raw, $drop_caption = false ) {
        if(!is_string($raw)||strlen($raw)>8192){return null;}
        if($drop_caption){$raw=preg_replace('~(?<=>)[^<]+(?=<)|\A[^<]+|(?<=>)[^<]+\z~s','',$raw);}
        if(''!==trim(html_entity_decode(wp_strip_all_tags($raw),ENT_QUOTES|ENT_HTML5,'UTF-8'))){return null;}
        if(!preg_match_all('~</?(?:div|section|aside|span)\b[^>]*>|\s+~i',$raw,$matches,PREG_OFFSET_CAPTURE)){return ''===$raw?'':null;}
        $offset=0;$out='';
        foreach($matches[0]as$match){if($match[1]!==$offset){return null;}$tag=$match[0];$offset+=strlen($tag);if(''===trim($tag)){$out.=$tag;continue;}
            if(preg_match('~\A</(div|section|aside|span)\s*>\z~iD',$tag,$end)){$out.='</'.strtolower($end[1]).'>';continue;}
            if(!preg_match('~\A<(div|section|aside|span)\b(.*?)>\z~isD',$tag,$open)){return null;}$attr=$open[2];$clean='';
            if(preg_match_all('~\s+([a-zA-Z_:][-a-zA-Z0-9_:.]*)\s*=\s*(["\'])(.*?)\2~s',$attr,$pairs,PREG_SET_ORDER)){
                $rest=preg_replace('~\s+([a-zA-Z_:][-a-zA-Z0-9_:.]*)\s*=\s*(["\'])(.*?)\2~s','',$attr);if(''!==trim($rest)){return null;}
                foreach($pairs as$pair){$key=strtolower($pair[1]);$value=html_entity_decode($pair[3],ENT_QUOTES|ENT_HTML5,'UTF-8');
                    if('class'===$key){$value=self::classes($value);}elseif('style'===$key){$value=self::safe_style($value);}else{continue;}
                    if(''!==$value){$clean.=' '.$key.'="'.htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'"';}
                }
            }elseif(''!==trim($attr)){return null;}
            $out.='<'.strtolower($open[1]).$clean.'>';
        }
        return $offset===strlen($raw)?$out:null;
    }
    private static function wrapper( array $block, array $context, $child_index = 0 ) {
        $name=$block['blockName']??'';
        if(!is_string($name)||!in_array($name,array('core/group','vk-blocks/border-box','loos/cap-block'),true)||!self::registered($name,$context)||!is_array($block['innerBlocks']??null)||count($block['innerBlocks'])<1||count($block['innerBlocks'])>64||!array_key_exists($child_index,$block['innerBlocks'])){return null;}
        $parts=$block['innerContent']??null;if(!is_array($parts)||count($parts)>132||count(array_filter($parts,static function($p){return null===$p;}))!==count($block['innerBlocks'])){return null;}
        $clean=array();$index=0;$drop=in_array($name,array('vk-blocks/border-box','loos/cap-block'),true);
        foreach($parts as$part){if(null===$part){if($index===$child_index){$clean[]=null;}++$index;continue;}$v=self::shell_part($part,$drop);if(null===$v){return null;}$clean[]=$v;}
        $stack=array();foreach($clean as$part){if(null===$part){if(!$stack){return null;}continue;}preg_match_all('~<(/?)(div|section|aside|span)\b[^>]*>~i',$part,$tags,PREG_SET_ORDER);foreach($tags as$tag){if('/'===$tag[1]){if(array_pop($stack)!==strtolower($tag[2])){return null;}}else{$stack[]=strtolower($tag[2]);if(count($stack)>8){return null;}}}}if($stack){return null;}
        $raw_attrs=(array)($block['attrs']??array());$attrs=self::attrs($raw_attrs);
        if('core/group'===$name){
            $declared=$raw_attrs['tagName']??'div';$shell=implode('',array_filter($clean,'is_string'));
            if(!is_string($declared)||!in_array($declared,array('div','section','aside'),true)||!preg_match('~<([a-z]+)\b~i',$shell,$outer)||strtolower($outer[1])!==$declared){return null;}
            if(array_key_exists('tagName',$raw_attrs)){$attrs['tagName']=$declared;}
        }
        if('core/group'!==$name){foreach($raw_attrs as$key=>$value){if(!in_array($key,array('className','style','align','backgroundColor','textColor','borderColor','fontSize','layout','anchor','metadata'),true)&&null!==$value&&''!==$value&&false!==$value){return null;}}}
        return array('blockName'=>$name,'attrs'=>$attrs,'parts'=>$clean);
    }
    private static function list_candidates( array $blocks, array $context, array &$out, array $chain=array(), $depth=0, ?array $parent=null ) {
        if($depth>12||count($out)>512){return;}
        $faq_level=null;
        foreach($blocks as$index=>$block){if(!is_array($block)){continue;}$name=$block['blockName']??'';$current=$chain;
            if(null!==$parent){$wrapper=self::wrapper($parent,$context,$index);$current=null===$wrapper?array():array_merge($chain,array($wrapper));if(count($current)>4){$current=array();}}
            if('core/heading'===$name){$level=(int)($block['attrs']['level']??2);$text=trim(wp_strip_all_tags((string)($block['innerHTML']??'')));
                if(preg_match('/^(?:FAQ|よくある(?:ご)?質問|質問と回答|Frequently asked questions)\s*[:：]?$/iu',$text)){$faq_level=$level;continue;}
                if(null!==$faq_level&&$level<=$faq_level){$faq_level=null;}
            }
            // FAQ answers and nested lists are not evidence for the site's body-list presentation.
            $classes=(string)($block['attrs']['className']??'');
            if(null!==$faq_level||false!==stripos((string)$name,'faq')||'core/details'===$name||preg_match('/(?:^|\s)(?:marr-faq|marr-faq-answer|is-style-faq(?:-[a-z-]+)?)(?:\s|$)/',$classes)){continue;}
            if('core/list'===$name){$attrs=array();$class=self::classes($block['attrs']['className']??'');if(''!==$class){$attrs['className']=$class;}$out[]=array('kind'=>'list','ordered'=>!empty($block['attrs']['ordered']),'wrappers'=>$current,'list_attrs'=>$attrs);continue;}
            self::list_candidates((array)($block['innerBlocks']??array()),$context,$out,$current,$depth+1,$block);
        }
    }
    private static function choose( array $candidates, $preferred, $majority = false ) {
        if(!$candidates){return null;}$groups=array();
        $selected=array_values(array_filter($candidates,static function($item)use($preferred){return $preferred>0&&$item['source']['post_id']===$preferred;}));if($selected){$candidates=$selected;}
        $eligible=count($candidates);$boxed=count(array_filter($candidates,static function($item){return !empty($item['style']['wrappers']);}));
        if($majority&&!$selected){
            // First learn whether boxes are usual at all; variants need not each be a majority.
            // A minority of decorated lists never decorates every list on the site.
            if($boxed*2<=$eligible){return array('kind'=>'list','wrappers'=>array(),'list_attrs'=>array(),'evidence'=>array('boxed_observations'=>$boxed,'total'=>$eligible,'selection'=>'no_majority_plain_fallback'));}
            $candidates=array_values(array_filter($candidates,static function($item){return !empty($item['style']['wrappers']);}));
        }
        foreach($candidates as$item){$hash=self::hash($item['style']);if(!isset($groups[$hash])){$groups[$hash]=array('style'=>$item['style'],'count'=>0,'first'=>$item['ordinal'],'source'=>$item['source'],'preferred'=>false);}$groups[$hash]['count']++;if($preferred>0&&$item['source']['post_id']===$preferred){$groups[$hash]['preferred']=true;}}
        uasort($groups,static function($a,$b){if($a['count']!==$b['count']){return $b['count']<=>$a['count'];}return $a['first']<=>$b['first'];});$best=reset($groups);
        $best['style']['evidence']=array('post_id'=>$best['source']['post_id'],'content_sha256'=>$best['source']['content_sha256'],'observations'=>$best['count'],'boxed_observations'=>$boxed,'total'=>$eligible,'selection'=>$selected?'selected_example':'automatic_frequency');return $best['style'];
    }
    /** Examples: public post_id/content only, newest/preferred ordering supplied by caller. */
    public static function derive( array $examples, array $context=array() ) {
        $faq=array();$lists=array();$warnings=array();$ordinal=0;$bytes=0;
        foreach(array_slice($examples,0,self::MAX_EXAMPLES)as$example){if(!is_array($example)||!is_string($example['content']??null)||strlen($example['content'])>1048576){$warnings[]=self::warning('style_example_invalid');continue;}$bytes+=strlen($example['content']);if($bytes>8388608){$warnings[]=self::warning('style_example_budget');break;}
            $blocks=parse_blocks($example['content']);$source=array('post_id'=>max(0,(int)($example['post_id']??0)),'content_sha256'=>hash('sha256',$example['content']));
            $style=class_exists(Article_FAQ_Style::class)?Article_FAQ_Style::extract($blocks,$context):null;
            if(is_array($style)){$faq[]=array('style'=>$style,'source'=>$source,'ordinal'=>$ordinal++);}
            $found=array();self::list_candidates($blocks,$context,$found);foreach($found as$style){$lists[]=array('style'=>$style,'source'=>$source,'ordinal'=>$ordinal++);}
        }
        $preferred=max(0,(int)($context['preferred_post_id']??0));$ordered=array_values(array_filter($lists,static function($row){return !empty($row['style']['ordered']);}));$unordered=array_values(array_filter($lists,static function($row){return empty($row['style']['ordered']);}));
        $theme=(is_string($context['theme_signature']??null)&&preg_match('/\A[a-f0-9]{64}\z/D',$context['theme_signature']))?$context['theme_signature']:null;
        $profile=array('schema'=>self::VERSION,'faq'=>self::choose($faq,$preferred),'lists'=>array('ordered'=>self::choose($ordered,$preferred,true),'unordered'=>self::choose($unordered,$preferred,true)),'theme_signature'=>$theme,'warnings'=>$warnings);
        $profile['signature']=self::hash(array('schema'=>$profile['schema'],'faq'=>$profile['faq'],'lists'=>$profile['lists'],'theme_signature'=>$theme));return $profile;
    }
    private static function compatible_theme( array $profile, array $context ) {
        $before=$profile['theme_signature']??null;$now=$context['theme_signature']??null;
        return !is_string($before)||!is_string($now)||hash_equals($before,$now);
    }
    public static function render_faq( array $items, array $profile, array $context=array() ) {
        $mode=$context['faq_style']??'inherit';if('none'===$mode){return array('html'=>'','warnings'=>array(),'style'=>'none');}
        $compatible=self::compatible_theme($profile,$context);$style=('core'===$mode||!$compatible)?array():((array)($profile['faq']??array()));
        $out=Article_FAQ_Style::render($items,$style,$context);if(!$compatible){$out['warnings'][]=self::warning('style_theme_changed');}return $out;
    }
    /** The supplied list already contains only newly generated content. Its order and links are retained. */
    public static function render_list( array $list, array $profile, array $context=array() ) {
        if('core/list'!==($list['blockName']??null)){return array('block'=>$list,'html'=>serialize_block($list),'warnings'=>array(self::warning('style_list_input')),'style'=>'unmodified');}
        if(!self::compatible_theme($profile,$context)){return array('block'=>$list,'html'=>serialize_block($list),'warnings'=>array(self::warning('style_theme_changed')),'style'=>'core');}
        $bucket=!empty($list['attrs']['ordered'])?'ordered':'unordered';$style=isset($profile['lists'][$bucket])&&is_array($profile['lists'][$bucket])?$profile['lists'][$bucket]:array();
        if('plain'===($context['list_style']??'inherit')||!$style){return array('block'=>$list,'html'=>serialize_block($list),'warnings'=>array(),'style'=>'core');}
        $warnings=array();$attrs=self::attrs((array)($style['list_attrs']??array()));unset($attrs['ordered']);
        if('no_majority_plain_fallback'===($style['evidence']['selection']??'')){$warnings[]=self::warning('style_list_no_majority');}
        // Existing generated attributes win over inferred style, especially ordered/start/reversed.
        $list['attrs']=array_replace_recursive($attrs,(array)($list['attrs']??array()));
        if(!empty($attrs['className'])&&isset($list['innerContent'][0])&&is_string($list['innerContent'][0])){
            $class=self::classes($list['attrs']['className']??'');$update=static function($match)use($class){$tail=$match[2];if(preg_match('/\sclass=(["\'])(.*?)\1/s',$tail,$existing)){$joined=implode(' ',array_values(array_unique(preg_split('/\s+/',trim(html_entity_decode($existing[2],ENT_QUOTES,'UTF-8').' '.$class)))));$tail=preg_replace('/\sclass=(["\'])(.*?)\1/s',' class="'.htmlspecialchars($joined,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'"',$tail,1);}else{$tail.=' class="'.htmlspecialchars($class,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'"';}return '<'.$match[1].$tail.'>';};
            $list['innerContent'][0]=preg_replace_callback('/<(ul|ol)\b([^>]*)>/i',$update,$list['innerContent'][0],1);if(isset($list['innerHTML'])){$list['innerHTML']=preg_replace_callback('/<(ul|ol)\b([^>]*)>/i',$update,$list['innerHTML'],1);}
        }$node=$list;
        foreach(array_reverse(array_slice((array)($style['wrappers']??array()),0,4))as$wrapper){
            $check=array('blockName'=>$wrapper['blockName']??'','attrs'=>$wrapper['attrs']??array(),'innerBlocks'=>array($node),'innerContent'=>$wrapper['parts']??array());
            $safe=self::wrapper($check,$context);if(null===$safe){$warnings[]=self::warning('style_box_unavailable');continue;}
            $node=array('blockName'=>$safe['blockName'],'attrs'=>$safe['attrs'],'innerBlocks'=>array($node),'innerHTML'=>implode('',array_filter($safe['parts'],'is_string')),'innerContent'=>$safe['parts']);
        }
        return array('block'=>$node,'html'=>serialize_block($node),'warnings'=>$warnings,'style'=>$node['blockName']==='core/list'?'core':'inherited_box');
    }
}
