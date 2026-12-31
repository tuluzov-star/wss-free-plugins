<?php
/**
 * Incrementally maintained, bounded SymSpell-inspired word dictionary.
 * This is our own implementation, not a bundled SymSpell dependency.
 */
defined('ABSPATH') || exit;

final class WSS_Search_Typos {
    public const SCHEMA = '1';
    private const BATCH = 20;
    private const PREFIX = 12;
    private const MAX_DISTANCE = 2;
    private const REBUILD_HOOK = 'wss_search_dictionary_batch';
    private const REINDEX_HOOK = 'wss_search_dictionary_post';

    private static function table(string $name): string {
        global $wpdb;
        return $wpdb->prefix.'wss_search_'. $name;
    }

    public static function install(): void {
        if (get_option('wss_search_dictionary_schema') === self::SCHEMA) return;
        global $wpdb;
        require_once ABSPATH.'wp-admin/includes/upgrade.php';
        $collate = $wpdb->get_charset_collate();
        $words = self::table('words');
        $deletes = self::table('deletes');
        $documents = self::table('document_words');
        dbDelta("CREATE TABLE $words (
            post_type varchar(32) NOT NULL,
            token varchar(48) NOT NULL,
            frequency bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (post_type,token)
        ) $collate;");
        dbDelta("CREATE TABLE $deletes (
            post_type varchar(32) NOT NULL,
            deletion varchar(48) NOT NULL,
            token varchar(48) NOT NULL,
            PRIMARY KEY  (post_type,deletion,token)
        ) $collate;");
        dbDelta("CREATE TABLE $documents (
            post_id bigint(20) unsigned NOT NULL,
            post_type varchar(32) NOT NULL,
            token varchar(48) NOT NULL,
            PRIMARY KEY  (post_id,token),
            KEY token_type (post_type,token)
        ) $collate;");
        update_option('wss_search_dictionary_schema',self::SCHEMA,false);
    }

    public static function register(): void {
        add_action(self::REBUILD_HOOK,array(__CLASS__,'batch'));
        add_action(self::REINDEX_HOOK,array(__CLASS__,'sync_post'),10,1);
        add_action('save_post',array(__CLASS__,'post_saved'),99,1);
        add_action('before_delete_post',array(__CLASS__,'post_saved'),99,1);
        add_action('woocommerce_update_product',array(__CLASS__,'post_saved'),99,1);
        add_action('woocommerce_new_product',array(__CLASS__,'post_saved'),99,1);
        add_action('admin_post_wss_dictionary_rebuild',array(__CLASS__,'admin_rebuild'));
        add_action('admin_post_wss_dictionary_resume',array(__CLASS__,'admin_resume'));
    }

    public static function state(): array {
        $v = get_option('wss_search_dictionary_state',array());
        return is_array($v) ? array_merge(array('status'=>'not_built','cursor'=>0,'processed'=>0,'started'=>0,'error'=>''),$v) : array('status'=>'not_built','cursor'=>0,'processed'=>0,'started'=>0,'error'=>'');
    }

    public static function admin_rebuild(): void {
        if (!current_user_can('manage_options')) wp_die(__('Access denied', 'wss-woo-ajax-search'), '',array('response'=>403));
        check_admin_referer('wss_dictionary_rebuild');
        self::install();
        self::start_rebuild();
        wp_safe_redirect(admin_url('admin.php?page=wss-search-advanced&dictionary=started'));
        exit;
    }

    public static function admin_resume(): void {
        if (!current_user_can('manage_options')) wp_die(__('Access denied', 'wss-woo-ajax-search'), '',array('response'=>403));
        check_admin_referer('wss_dictionary_resume');
        if (self::state()['status']==='building') self::schedule_batch();
        wp_safe_redirect(admin_url('admin.php?page=wss-search-advanced&dictionary=resumed'));
        exit;
    }

    public static function start_rebuild(): void {
        self::install();
        global $wpdb;
        // Do not destroy the previous READY index if a rebuild is already running.
        $state = self::state();
        if ($state['status']==='building') return;
        foreach (array('document_words','deletes','words') as $name) {
            $wpdb->query('DELETE FROM '.self::table($name));
        }
        update_option('wss_search_dictionary_state',array('status'=>'building','cursor'=>0,'processed'=>0,'started'=>time(),'error'=>''),false);
        self::schedule_batch();
    }

    private static function schedule_batch(): void {
        if (!wp_next_scheduled(self::REBUILD_HOOK)) wp_schedule_single_event(time()+5,self::REBUILD_HOOK);
    }

    private static function unicode_chars(string $text): array {
        return preg_split('//u',$text,-1,PREG_SPLIT_NO_EMPTY) ?: array();
    }

    private static function norm(string $text): string {
        return str_replace('ё','е',WSS_Search_Engine::normalize($text));
    }

    private static function length(string $text): int {
        return function_exists('mb_strlen') ? mb_strlen($text,'UTF-8') : count(self::unicode_chars($text));
    }

    /** Extract unique letters-only words from titles; no SKU correction. */
    public static function tokens(string $title): array {
        $title=self::norm($title);
        preg_match_all('/[\p{L}]+/u',$title,$m);
        $words=array();
        foreach ($m[0] as $word) {
            $length=self::length($word);
            if ($length>=4 && $length<=24 && preg_match('/\p{L}/u',$word)) $words[$word]=$word;
        }
        return array_values(array_slice($words,0,35));
    }

    /** At most two deletions, on a bounded prefix; Unicode and deterministic. */
    public static function deletes(string $word): array {
        $chars=self::unicode_chars(self::norm($word));
        if (count($chars)>self::PREFIX) $chars=array_slice($chars,0,self::PREFIX);
        $max=count($chars)>=8?2:1;
        $out=array(implode('',$chars)=>true);
        $front=array(implode('',$chars));
        for ($depth=1;$depth<=$max;$depth++) {
            $next=array();
            foreach($front as $part) {
                $c=self::unicode_chars($part);
                for($i=0;$i<count($c);$i++) {
                    $modified=$c;array_splice($modified,$i,1);
                    $candidate=implode('',$modified);
                    if (!isset($out[$candidate])) {
                        $out[$candidate]=true;
                        $next[]=$candidate;
                    }
                }
            }
            $front=$next;
        }
        return array_keys($out);
    }

    /** True Damerau-Levenshtein (adjacent swaps count as 1) for short UTF-8 words. */
    public static function distance(string $one,string $two,int $limit=2): int {
        $a=self::unicode_chars(self::norm($one));$b=self::unicode_chars(self::norm($two));
        $n=count($a);$m=count($b);
        if ($n>24||$m>24||abs($n-$m)>$limit) return $limit+1;
        if (!$n) return $m; if (!$m) return $n;
        $max=$n+$m;
        $d=array_fill(0,$n+2,array_fill(0,$m+2,0));
        $d[0][0]=$max;
        for($i=0;$i<=$n;$i++) {$d[$i+1][0]=$max;$d[$i+1][1]=$i;}
        for($j=0;$j<=$m;$j++) {$d[0][$j+1]=$max;$d[1][$j+1]=$j;}
        $last=array();
        for($i=1;$i<=$n;$i++) {
            $db=0;
            for($j=1;$j<=$m;$j++) {
                $i1=$last[$b[$j-1]]??0;
                $j1=$db;
                $cost=1;
                if($a[$i-1]===$b[$j-1]) {$cost=0;$db=$j;}
                $d[$i+1][$j+1]=min($d[$i][$j]+$cost,$d[$i+1][$j]+1,$d[$i][$j+1]+1,$d[$i1][$j1]+($i-$i1-1)+1+($j-$j1-1));
            }
            $last[$a[$i-1]]=$i;
        }
        return $d[$n+1][$m+1];
    }

    private static function update_word(string $type,string $word,int $delta): void {
        global $wpdb;
        $words=self::table('words');$deletes=self::table('deletes');
        if($delta>0) {
            $wpdb->query($wpdb->prepare("INSERT INTO $words (post_type,token,frequency) VALUES (%s,%s,1) ON DUPLICATE KEY UPDATE frequency=frequency+1",$type,$word));
            $values=array();$params=array();
            foreach(self::deletes($word) as $deletion) {
                $values[]='(%s,%s,%s)';array_push($params,$type,$deletion,$word);
            }
            if ($values) $wpdb->query($wpdb->prepare("INSERT IGNORE INTO $deletes (post_type,deletion,token) VALUES ".implode(',',$values),$params));
        } else {
            $wpdb->query($wpdb->prepare("UPDATE $words SET frequency=frequency-1 WHERE post_type=%s AND token=%s AND frequency>0",$type,$word));
            $count=$wpdb->get_var($wpdb->prepare("SELECT frequency FROM $words WHERE post_type=%s AND token=%s",$type,$word));
            if($count!==null && (int)$count===0) {
                $wpdb->query($wpdb->prepare("DELETE FROM $deletes WHERE post_type=%s AND token=%s",$type,$word));
                $wpdb->query($wpdb->prepare("DELETE FROM $words WHERE post_type=%s AND token=%s AND frequency=0",$type,$word));
            }
        }
    }

    /** Mirror the search endpoint's WooCommerce visibility rules. */
    private static function searchable_product(int $id): bool {
        if (!function_exists('wc_get_product')) return false;
        $product=wc_get_product($id);
        return $product instanceof WC_Product && $product->is_visible()
            && !in_array($product->get_catalog_visibility(),array('hidden','catalog'),true);
    }

    /** Synchronize only a changed document: no full dictionary rebuild on updates. */
    public static function sync_post(int $id): void {
        if (get_option('wss_search_dictionary_schema')!==self::SCHEMA) return;
        if (self::state()['status']!=='ready') {
            // Changes arriving while a rebuild is in progress must not be lost.
            if (self::state()['status']==='building') self::schedule_post($id,90);
            return;
        }
        $post=get_post($id);
        $types=wp_list_pluck(WSS_Woo_Ajax_Search::searchable_types(), 'name');

        $new_type=$post instanceof WP_Post && isset($types[$post->post_type]) && $post->post_status==='publish' && $post->post_password==='' ? $post->post_type : '';
        if ($new_type==='product' && !self::searchable_product($id)) $new_type='';
        $new=$new_type?self::tokens((string)$post->post_title):array();
        global $wpdb;
        $table=self::table('document_words');
        $old=$wpdb->get_results($wpdb->prepare("SELECT post_type,token FROM $table WHERE post_id=%d",$id),ARRAY_A);
        $oldkeys=array(); foreach((array)$old as $o) $oldkeys[$o['post_type'].'|'.$o['token']]=$o;
        $newkeys=array(); foreach($new as $word) $newkeys[$new_type.'|'.$word]=$word;
        foreach($oldkeys as $key=>$record) {
            if(isset($newkeys[$key]))continue;
            $wpdb->delete($table,array('post_id'=>$id,'token'=>$record['token']),array('%d','%s'));
            self::update_word($record['post_type'],$record['token'],-1);
        }
        foreach($newkeys as $key=>$word) {
            if(isset($oldkeys[$key]))continue;
            $ok=$wpdb->insert($table,array('post_id'=>$id,'post_type'=>$new_type,'token'=>$word),array('%d','%s','%s'));
            if($ok) self::update_word($new_type,$word,1);
        }
    }

    private static function schedule_post(int $post_id,int $delay): void {
        $args=array($post_id);
        if (!wp_next_scheduled(self::REINDEX_HOOK,$args)) wp_schedule_single_event(time()+$delay,self::REINDEX_HOOK,$args);
    }
    public static function post_saved(int $post_id): void {
        $state=self::state()['status'];
        if ($state!=='ready' && $state!=='building') return;
        self::schedule_post($post_id,40);
    }

    /** Prevent concurrent Cron executions from double-counting indexed documents. */
    public static function batch(): void {
        $lock='wss_search_dictionary_worker_lock';
        $stamp=time();
        if (!add_option($lock,$stamp,'',false)) {
            $current=(int)get_option($lock,0);
            if ($current>0 && $stamp-$current>300) {
                // A prior PHP process may have terminated without releasing its lease.
                delete_option($lock);
                if (!add_option($lock,$stamp,'',false)) return;
            } else return;
        }
        try {self::batch_worker();}
        finally {delete_option($lock);}
    }

    /** Small scheduled background batches, no full-table fetch into PHP memory. */
    private static function batch_worker(): void {
        if (get_option('wss_search_dictionary_schema')!==self::SCHEMA) return;
        $s=self::state();if($s['status']!=='building')return;
        global $wpdb;
        $posts=$wpdb->posts;
        $types=wp_list_pluck(WSS_Woo_Ajax_Search::searchable_types(), 'name');
        $types=array_slice(array_values($types),0,24);
        if (!$types) {update_option('wss_search_dictionary_state',array_merge($s,array('status'=>'ready')),false);return;}
        $placeholders=implode(',',array_fill(0,count($types),'%s'));
        $sql="SELECT ID,post_type,post_title FROM $posts WHERE ID>%d AND post_status='publish' AND post_password='' AND post_type IN ($placeholders) ORDER BY ID ASC LIMIT ".self::BATCH;
        $found=$wpdb->get_results($wpdb->prepare($sql,array_merge(array((int)$s['cursor']),$types)));
        if(!is_array($found)){update_option('wss_search_dictionary_state',array_merge($s,array('status'=>'error','error'=>'Database query failed')),false);return;}
        $table=self::table('document_words');
        foreach ($found as $post) {
            $allowed=$post->post_type!=='product' || self::searchable_product((int)$post->ID);
            foreach($allowed ? self::tokens((string)$post->post_title) : array() as $word) {
                $insert=$wpdb->insert($table,array('post_id'=>(int)$post->ID,'post_type'=>(string)$post->post_type,'token'=>$word),array('%d','%s','%s'));
                if ($insert === false) {
                    // Duplicate mapping can occur after a retry, but other SQL failures
                    // must be visible to the admin and must stop the rebuild.
                    $error=(string)$wpdb->last_error;
                    if ($error!=='' && stripos($error,'Duplicate entry')===false) {
                        update_option('wss_search_dictionary_state',array_merge($s,array('status'=>'error','error'=>__('Could not write the dictionary to MySQL', 'wss-woo-ajax-search'))),false);
                        return;
                    }
                } else self::update_word((string)$post->post_type,$word,1);
            }
            $s['cursor']=(int)$post->ID;
            $s['processed']++;
        }
        if(count($found)<self::BATCH) {
            $s['status']='ready';$s['finished']=time();
        }
        update_option('wss_search_dictionary_state',$s,false);
        if($s['status']==='building')self::schedule_batch();
    }

    /** Frequencies are title-document counts, not user query frequencies. */
    private static function candidate(string $word,array $types,int $max): string {
        global $wpdb;
        $words=self::table('words');$deletes=self::table('deletes');
        $types=array_values(array_filter(array_unique(array_map('sanitize_key',$types))));
        if(!$types)return '';
        $in=implode(',',array_fill(0,count($types),'%s'));
        $existing=$wpdb->get_var($wpdb->prepare("SELECT token FROM $words WHERE post_type IN ($in) AND token=%s LIMIT 1",array_merge($types,array($word))));
        if($existing!==null)return '';
        $keys=self::deletes($word);
        $kin=implode(',',array_fill(0,count($keys),'%s'));
        $sql="SELECT d.token, MAX(w.frequency) AS frequency FROM $deletes d INNER JOIN $words w ON w.post_type=d.post_type AND w.token=d.token WHERE d.post_type IN ($in) AND d.deletion IN ($kin) GROUP BY d.token ORDER BY frequency DESC LIMIT 250";
        $rows=$wpdb->get_results($wpdb->prepare($sql,array_merge($types,$keys)));
        if(!is_array($rows))return '';
        $best='';$bestdist=$max+1;$bestfreq=-1;
        foreach($rows as $entry) {
            $token=(string)$entry->token;
            $dist=self::distance($word,$token,$max);
            $freq=(int)$entry->frequency;
            if($dist===0) return '';
            if($dist>$max)continue;
            if($dist<$bestdist || ($dist===$bestdist && $freq>$bestfreq)) {
                $best=$token;$bestdist=$dist;$bestfreq=$freq;
            }
        }
        return $best;
    }

    /** Replace at most two uncertain words; preserve numbers and model identifiers. */
    public static function suggest(string $query,array $post_types): string {
        if(self::state()['status']!=='ready')return '';
        $query=WSS_Search_Engine::normalize($query);
        if($query==='' || self::length($query)>80)return '';
        $pieces=preg_split('/(\s+)/u',$query,-1,PREG_SPLIT_DELIM_CAPTURE);
        if(!is_array($pieces) || count($pieces)>13)return '';
        $changed=0;
        foreach($pieces as &$word) {
            if(!preg_match('/^\p{L}+$/u',$word))continue;
            $length=self::length($word);
            if($length<4 || $length>24)continue;
            $normalized=self::norm($word);
            $limit=$length>=8?2:1;
            $suggest=self::candidate($normalized,$post_types,$limit);
            if($suggest!=='' && $suggest!==$normalized) {
                $word=$suggest;
                if(++$changed>=2)break;
            }
        }
        unset($word);
        return $changed?implode('',$pieces):'';
    }
}
