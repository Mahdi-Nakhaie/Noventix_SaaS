<?php
declare(strict_types=1);

/* Acceptance checks for profiles, the follow relationship and the two lists.
 *
 * The checks run against the real services and the real renderers on a
 * throwaway database: the relationship rules, the counters, the two lists, the
 * profile's activity tabs, the discovery list, the privacy boundary and the
 * markup a visitor receives.
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('PROFILE_DB') ?: '/tmp/nv-pf/db.sqlite'));
require ROOT.'/src/app.php';
require_once ROOT.'/src/views.php';
require_once ROOT.'/src/community_shared.php';
require_once ROOT.'/src/community_feed.php';
require_once ROOT.'/src/community_feed_views.php';
require_once ROOT.'/src/community_post.php';
require_once ROOT.'/src/community_post_views.php';
require_once ROOT.'/src/community_follow.php';
require_once ROOT.'/src/community_profile.php';
require_once ROOT.'/src/community_profile_views.php';
require_once ROOT.'/src/profile_views.php';

$pass=0; $fail=0;
function ok(bool $c,string $l): void { global $pass,$fail; if ($c) { $pass++; echo "  ok  $l\n"; } else { $fail++; echo "  FAIL $l\n"; } }
function throws_follow(callable $fn,int $status,string $label): void {
    try { $fn(); ok(false,$label.' (no error raised)'); }
    catch (FollowError $e) { ok($e->status===$status,$label); }
    catch (Throwable $e) { ok(false,$label.' ('.$e->getMessage().')'); }
}

db()->exec(file_get_contents(ROOT.'/database/schema.sqlite.sql'));

$phoneSeq=0;
function make_user(string $name,string $status='active',string $role='student'): int {
    global $phoneSeq;
    $phoneSeq++;
    q('INSERT INTO users(name,phone,role,status) VALUES (?,?,?,?)',[$name,'09994'.str_pad((string)$phoneSeq,6,'0',STR_PAD_LEFT),$role,$status]);
    return (int)db()->lastInsertId();
}
function make_post(int $author,string $title,string $status='published',string $kind='discussion'): int {
    q("INSERT INTO community_posts(user_id,title,body,kind,category,status) VALUES (?,?,?,?,'general',?)",[$author,$title,'متن پست برای آزمون پروفایل.',$kind,$status]);
    return (int)db()->lastInsertId();
}
function v(int $id): array { return ['id'=>$id,'role'=>'student','name'=>'کاربر']; }

$sara=make_user('سارا');
$amir=make_user('امیر');
$negar=make_user('نگار');
$suspended=make_user('تعلیق‌شده','suspended');
$admin=make_user('مدیر','active','admin');

echo "the follow table is the one the product already had\n";
{
    $columns=array_column(db()->query('PRAGMA table_info(user_follows)')->fetchAll(),'name');
    ok($columns===['follower_id','followed_id','created_at'],'no parallel table and no extra column was added');
    ok((bool)db()->query("SELECT name FROM sqlite_master WHERE type='index' AND name='idx_follows_followed'")->fetchColumn(),'the followed column keeps its index');
}

echo "\nfollowing a member creates one real row\n";
{
    $state=follow_add($sara,$amir);
    ok($state['following']===true,'the relationship reports itself as created');
    ok((int)q('SELECT COUNT(*) FROM user_follows WHERE follower_id=? AND followed_id=?',[$sara,$amir])->fetchColumn()===1,'exactly one row exists');
    ok(follow_is($sara,$amir)===true,'the state reads back');
    ok(follow_counts($amir)['followers']===1,'the follower count is one');
    ok(follow_counts($sara)['following']===1,'the following count is one');

    follow_add($sara,$amir);
    ok((int)q('SELECT COUNT(*) FROM user_follows WHERE follower_id=? AND followed_id=?',[$sara,$amir])->fetchColumn()===1,'a second follow is a no-op, never a duplicate');
    ok(follow_counts($amir)['followers']===1,'the count did not move');
}

echo "\na member cannot follow themselves or a member who is not there\n";
{
    throws_follow(static fn()=>follow_add($sara,$sara),422,'following yourself is refused');
    throws_follow(static fn()=>follow_add($sara,999999),404,'following an unknown id is refused');
    throws_follow(static fn()=>follow_add($sara,$suspended),404,'following a suspended account is refused');
    throws_follow(static fn()=>follow_add($sara,$admin),404,'following the owner account is refused');
    ok((int)q('SELECT COUNT(*) FROM user_follows WHERE followed_id=?',[$suspended])->fetchColumn()===0,'no row was written for the refused targets');
}

echo "\nunfollowing removes only the follower's own row\n";
{
    follow_add($negar,$amir);
    $state=follow_remove($sara,$amir);
    ok($state['following']===false,'the relationship reports itself as removed');
    ok(follow_is($sara,$amir)===false,'the state reads back as not following');
    ok(follow_is($negar,$amir)===true,'another member\'s follow is untouched');
    ok(follow_counts($amir)['followers']===1,'the follower count fell by exactly one');
    $state=follow_remove($sara,$amir);
    ok($state['following']===false,'removing a relationship that is gone is a no-op');
}

echo "\nthe two lists are real, counted and paginated\n";
{
    $fanCount=0;
    $fans=[];
    for ($i=1;$i<=24;$i++) { $fan=make_user('طرفدار '.$i); $fans[]=$fan; follow_add($fan,$negar); $fanCount++; }
    // The rate limit is a per-minute guard; a test that follows two dozen
    // accounts in one go stands where a real user's next minute would.
    $_SESSION['follow_rate']=[];
    follow_add($negar,$sara);
    $counts=follow_counts($negar);
    ok($counts['followers']===$fanCount,'the follower count is the real number of rows');
    ok($counts['following']===2,'the following count is the real number of rows');

    $first=follow_members($negar,'followers',v($sara),1);
    ok(count($first['members'])===FOLLOW_LIST_PAGE_SIZE,'the first page is one page long');
    ok($first['total']===$fanCount,'the total matches the rows');
    ok($first['pages']===2,'two pages for twenty-four followers');
    $second=follow_members($negar,'followers',v($sara),2);
    ok(count($second['members'])===$fanCount-FOLLOW_LIST_PAGE_SIZE,'the second page holds the rest');
    $ids=array_merge(array_column($first['members'],'id'),array_column($second['members'],'id'));
    ok(count($ids)===count(array_unique($ids)),'no member appears on two pages');

    $following=follow_members($negar,'following',v($sara),1);
    ok(count($following['members'])===2,'the following list holds exactly who this member follows');
    ok(array_column($following['members'],'id')===[$sara,$amir],'newest follow first');
    ok($following['members'][0]['is_self']===true,'the viewer\'s own row is marked as theirs');
    ok(array_key_exists('following',$following['members'][1]),'every row carries the viewer\'s relationship to it');

    $_SESSION['follow_rate']=[];
    $search=follow_members($negar,'followers',v($sara),1,'طرفدار 3');
    ok($search['total']===1,'search narrows the list to the real match');
    $none=follow_members($negar,'followers',v($sara),1,'نامی که نیست');
    ok($none['total']===0 && $none['members']===[],'a search with no match is an empty list, not a stale one');
}

echo "\nsuspended members stay out of the lists and the directory\n";
{
    // The row is written directly: a suspended account cannot create a new
    // follow through the service, and this case is about the lists hiding an
    // existing relationship, not about the write gate.
    q('INSERT OR IGNORE INTO user_follows(follower_id,followed_id) VALUES (?,?)',[$suspended,$negar]);
    $list=follow_members($negar,'followers',v($sara),1,'');
    ok(!in_array($suspended,array_column($list['members'],'id'),true),'a suspended follower is not listed');
    ok($list['total']===$fanCount,'and the total does not count them');

    $directory=learner_directory('',1);
    ok(!in_array($suspended,array_column($directory['learners'],'id'),true),'the directory leaves suspended accounts out');
    ok(!in_array($admin,array_column($directory['learners'],'id'),true),'the directory leaves the owner account out');
}

echo "\ndiscovery offers real members from real activity\n";
{
    q("INSERT INTO xp_transactions(user_id,source,source_key,amount,label) VALUES (?,?,?,?,?)",[$amir,'project','pf-1',900,'project_completion']);
    // A reader who follows nobody yet: the list has to be about them, not
    // about the members another test already followed.
    $scout=make_user('کاوشگر');
    $suggestions=follow_suggestions(v($scout),6);
    $ids=array_column($suggestions,'id');
    ok(!in_array($scout,$ids,true),'the viewer is never suggested to themselves');
    ok(!in_array($suspended,$ids,true),'a suspended account is not suggested');
    ok(!in_array($admin,$ids,true),'the owner account is not suggested');
    follow_add($scout,$negar);
    $afterFollow=array_column(follow_suggestions(v($scout),6),'id');
    ok(!in_array($negar,$afterFollow,true),'a member already followed is not suggested');
    ok($suggestions[0]['id']===$amir,'the member with the most earned XP leads the list');
    ok($suggestions[0]['xp']===900,'the XP shown is the stored XP');
    ok($suggestions[0]['following']===false,'a suggestion is not yet followed');
}

echo "\nthe profile page states the real identity and counters\n";
{
    $post=make_post($amir,'پست آزمون پروفایل');
    $hidden=make_post($amir,'پست مخفی پروفایل','hidden');
    $profile=member_public_profile($amir);
    ok($profile!==null,'a real member has a public profile');
    ok($profile['name']==='امیر','the name is the stored one');
    ok(profile_community_counts($amir)['posts']===1,'only the published post is counted');

    $html=community_profile_page_html($profile,false,true);
    ok(str_contains($html,'<h1>امیر</h1>'),'the profile heading is the member name');
    ok(str_contains($html,'data-follow-count-for="'.$amir.'"'),'the follower count is marked for the follow control');
    ok(str_contains($html,'href="/member/'.$amir.'/followers"'),'the follower count links to the real list');
    ok(str_contains($html,'href="/member/'.$amir.'/following"'),'the following count links to the real list');
    ok(!str_contains($html,'09994'),'no phone number is printed');
    ok(!str_contains($html,'@'),'no email is printed');

    ok(str_contains($html,'class="profile-card sp-message"'),'the profile carries a separate message box');
    ok(str_contains($html,'href="/messages/'.$amir.'"'),'its one button opens the conversation page for this member');
    ok(str_contains($html,'ارسال پیام'),'the button is labelled with what it does');
    ok(str_contains($html,'نشان‌های تخصصی'),'the specialist badges section is on the profile');
    ok(str_contains($html,'id="specialist-badges"'),'and is the real specialist badge block');
    $asideStart=strpos($html,'<aside class="profile-column">');
    $specialistStart=strpos($html,'id="specialist-badges"');
    ok($asideStart!==false && $specialistStart!==false && $specialistStart>$asideStart,'the specialist badges section sits in the second column');
    ok(strpos($html,'class="profile-card sp-message"') < $specialistStart,'and follows the message box inside that column');
    ok(!str_contains($html,'data-three-scene'),'the hero no longer mounts the 3D canvas');
    ok(!str_contains($html,'sp-hero__scene'),'no 3D scene block is left in the hero');
    ok(!str_contains($html,'پروفایل مهارتی</span>') && !str_contains($html,'sp-hero__eyebrow'),'the skill-profile eyebrow is removed from the hero');
    ok(!str_contains($html,'جامعه یادگیرندگان'),'the learners breadcrumb is removed from the profile');
    ok(str_contains($html,'class="sp-code"'),'the code window is rendered');
    ok(str_contains($html,'data-sp-type'),'the code window is wired for the typing effect');
    ok(str_contains($html,'<div class="sp-code__scroll" dir="ltr"><pre class="sp-code__body" dir="ltr"'),'the code scroller declares the left-to-right direction in the markup');
    ok(str_contains($html,'class="profile-card sp-medal-card"'),'the skill medal sits in its own card in the second column');
    ok(strpos($html,'sp-medal-card') < strpos($html,'class="profile-card sp-about-card"') && strpos($html,'class="profile-card sp-about-card"') < strpos($html,'class="profile-card sp-message"'),'the second column orders the medal card, the about card, then the message box');
    ok(!str_contains($html,'class="eyebrow">ارتباط مستقیم') && !str_contains($html,'class="eyebrow">دربارهٔ این پروفایل') && !str_contains($html,'class="eyebrow">مدال مهارتی') && !str_contains($html,'class="eyebrow">نقشه مهارت') && !str_contains($html,'class="eyebrow">هویت تخصصی') && !str_contains($html,'class="eyebrow">مهارت<'),'the small purple eyebrows are gone from the profile cards');
    ok(str_contains($html,'<h2 class="sp-medal-card__title">مدال مهارتی</h2>'),'the medal card carries a real heading');
    ok(!str_contains($html,'نشان‌های منتخب') && !str_contains($html,'id="featured-badges"'),'the featured badges section is removed from the profile');
    ok(!str_contains($html,'profile-medal__en'),'the medal card no longer prints the English rank name');
    ok(!str_contains($html,'درس تکمیل‌شده'),'the completed-lessons stat is removed from the profile');
    ok(!str_contains($html,'درصدها فقط از پروژه‌های تأییدشدهٔ همین حساب'),'the percentages footnote is removed');
    ok(!str_contains($html,'lessons = ') && !str_contains($html,'focus = '),'the code snapshot carries no lessons or focus line');
    ok(!str_contains($html,'Data_Analysis'),'the hard-coded focus value is gone');
    ok(str_contains($html,'sp-message__head') && str_contains($html,'sp-message__btn'),'the message box carries the direct-contact head and the full-width button');
    ok(!str_contains($html,'class="pf-activity"'),'the posts / replies / projects activity tabs are gone');
    ok(!str_contains($html,'id="profile-activity"'),'no activity anchor is left behind');
    ok(!str_contains($html,'class="profile-card profile-projects"'),'the completed-projects card is gone');
    ok(!str_contains($html,'اعضایی که می‌توانید دنبال کنید'),'the follow suggestions are gone');
    ok(!str_contains($html,'حضور در جامعه'),'the community summary card is gone');
    ok(!str_contains($html,'مسیر این عضو'),'the follow summary card is gone');
}

echo "\nthe owner gets management, not a follow button\n";
{
    $own=community_profile_page_html(member_public_profile($amir),true,true);
    ok(!str_contains($own,'data-follow-form'),'the owner is not offered to follow themselves');
    ok(!str_contains($own,'ویرایش پروفایل'),'the owner no longer gets the manage link on the profile');
    ok(!str_contains($own,'پیام‌های من'),'and no inbox shortcut sits in the hero');
    ok(!str_contains($own,'class="profile-card sp-message"'),'the message box stays hidden on the owner view');
    ok(!str_contains($own,'عضو جامعه'),'the generic community label is removed');
    ok(!str_contains($own,'عضویت از'),'the join date line is removed');
    ok(!str_contains($own,'پروفایل مهارتی من'),'the personal-profile eyebrow is removed');
    ok(str_contains($own,'sp-facts'),'the follower / following counters stay on the owner view');
}

echo "\na guest is sent to sign in before following\n";
{
    $guest=community_profile_page_html(member_public_profile($amir),false,false);
    ok(str_contains($guest,'follow-btn--guest'),'the guest sees the follow invitation');
    ok(str_contains($guest,'href="/login?next='),'and it leads to the sign-in page with a return path');
    ok(!str_contains($guest,'data-follow-form'),'no signed-in follow form is rendered for a guest');
    ok(str_contains($guest,'href="/login?next='.rawurlencode('messages/'.$amir).'"'),'the message button leads a guest to sign in and back to the conversation');
    ok(!str_contains($guest,'href="/messages/'.$amir.'"'),'a guest never gets the direct conversation link');
    ok(str_contains($guest,'ورود برای پیام دادن'),'the guest button says sign-in is needed');
    $router=(string)file_get_contents(ROOT.'/src/router.php');
    ok(str_contains($router,'|messages/[1-9][0-9]*)$~D'),'the login handler accepts the conversation return path');
}

echo "\nthe profile activity tabs read real rows\n";
{
    $author=make_user('نویسندهٔ فعال');
    $p1=make_post($author,'اولین پست نویسنده');
    $p2=make_post($author,'دومین پست نویسنده');
    make_post($author,'پست مخفی نویسنده','hidden');
    q('INSERT INTO community_replies(post_id,user_id,body) VALUES (?,?,?)',[$p1,$author,'پاسخ نویسنده به پست خودش']);
    q('INSERT INTO community_replies(post_id,user_id,body) VALUES (?,?,?)',[$p1,$negar,'پاسخ نگار']);
    q("INSERT INTO community_replies(post_id,user_id,body,deleted_at) VALUES (?,?,?,?)",[$p1,$author,'پاسخ حذف‌شده','2026-01-01 00:00:00']);

    $posts=profile_posts($author,1);
    ok($posts['total']===2,'only published posts are counted');
    ok(array_column($posts['posts'],'id')===[$p2,$p1],'posts are newest first');
    $replies=profile_replies($author,1);
    ok($replies['total']===1,'a deleted reply is not counted');
    ok($replies['replies'][0]['post_id']===$p1,'a reply carries the post it belongs to');
    ok($replies['replies'][0]['post_title']==='اولین پست نویسنده','and that post\'s real title');

    $tabs=profile_activity_tabs($author,'posts',1,false);
    ok(str_contains($tabs,'class="pf-tab is-active"'),'the open tab is marked');
    ok(str_contains($tabs,'pf-post__title'),'the posts tab renders the real posts');
    ok(!str_contains($tabs,'پست مخفی نویسنده'),'the hidden post never reaches the tab');

    $replyTab=profile_activity_tabs($author,'replies',1,false);
    ok(str_contains($replyTab,'pf-reply__context'),'a reply is shown with its conversation');
    ok(str_contains($replyTab,'دیدن در گفت‌وگو'),'and links back into that conversation');

    $emptyTab=profile_activity_tabs($make=make_user('بی‌فعالیت'),'posts',1,false);
    ok(str_contains($emptyTab,'هنوز پستی منتشر نکرده است'),'a member with no posts gets an empty state');
}

echo "\nthe followers page is a real screen\n";
{
    $profile=member_public_profile($negar);
    $list=follow_members($negar,'followers',v($sara),1);
    $html=profile_follow_list_view($profile,$list,v($sara),'');
    ok(str_contains($html,'<h1>دنبال‌کنندگان نگار</h1>'),'the heading names the list and the member');
    ok(str_contains($html,'pf-member__name'),'the rows are real members');
    ok(str_contains($html,'pf-member__avatar'),'a row links to the real profile through its avatar');
    ok(str_contains($html,'data-follow-form') || str_contains($html,'pf-member__self'),'each row offers a follow control or says it is the viewer');
    ok(str_contains($html,'pf-search'),'the list can be searched');
    ok(str_contains($html,'pf-pager'),'a long list is paginated');

    $emptyList=follow_members($make=make_user('بی‌دنباله'),'followers',v($sara),1);
    $emptyHtml=profile_follow_list_view(member_public_profile($make),$emptyList,v($sara),'');
    ok(str_contains($emptyHtml,'هنوز دنبال‌کننده‌ای ندارد'),'a member with no followers gets a real empty state');
}

echo "\nthe following feed follows the real relationship\n";
{
    $reader=make_user('خواننده');
    $writer=make_user('نویسندهٔ دنبال‌شده');
    $other=make_user('نویسندهٔ دیگر');
    $kept=make_post($writer,'پست نویسندهٔ دنبال‌شده');
    $notKept=make_post($other,'پست نویسندهٔ دیگر');
    $hiddenPost=make_post($writer,'پست مخفی نویسندهٔ دنبال‌شده','hidden');

    $before=community_feed_page('following',$reader,null,null,time(),10);
    ok($before['state']==='following-empty','before any follow the feed is empty');
    ok($before['posts']===[],'and it shows no fabricated post');

    $_SESSION['follow_rate']=[];
    follow_add($reader,$writer);
    $after=community_feed_page('following',$reader,null,null,time(),10);
    $ids=array_column($after['posts'],'id');
    ok(in_array($kept,$ids,true),'a followed author\'s post appears');
    ok(!in_array($notKept,$ids,true),'an unfollowed author\'s post does not');
    ok(!in_array($hiddenPost,$ids,true),'a hidden post never appears');

    follow_remove($reader,$writer);
    $removed=community_feed_page('following',$reader,null,null,time(),10);
    ok(!in_array($kept,array_column($removed['posts'],'id'),true),'after unfollowing the post is gone from the feed');
    ok($removed['state']==='following-empty','and the feed is empty again');
}

echo "\nthe markup escapes what members write and hides what they must not show\n";
{
    $evil=make_user('<script>alert(1)</script>');
    $profile=member_public_profile($evil);
    $html=community_profile_page_html($profile,false,false);
    ok(!str_contains($html,'<script>alert(1)</script>'),'a member name containing markup is escaped');
    ok(str_contains($html,'&lt;script&gt;'),'it is escaped, not dropped');
}

echo "\nthe profile highlights only the strongest completed projects\n";
{
    $achiever=make_user('پروژه‌ساز');
    // Seven real completions with different awards: the card keeps the best
    // four, the tab the best six, and the weakest one is not printed at all.
    $awards=[120,80,300,40,200,160,60];
    $keyForXp=[];
    foreach ($awards as $index=>$xp) {
        $project=PROJECTS[$index];
        // A completion points at a real project and a real assessed run, so the
        // fixture creates them the way the product does instead of inventing ids.
        q('INSERT INTO projects(user_id,catalog_index) VALUES (?,?)',[$achiever,$index]);
        $projectId=(int)db()->lastInsertId();
        q("INSERT INTO workspace_runs(project_id,request_key,revision,entrypoint,snapshot_json,state) VALUES (?,?,1,'main.py','{}','recorded')",[$projectId,'pf-'.$index]);
        $runId=(int)db()->lastInsertId();
        q('INSERT INTO project_completions(user_id,learning_key,project_id,run_id,revision,snapshot_hash,assessment_version,xp,completed_at) VALUES (?,?,?,?,1,?,?,?,?)',
            [$achiever,$project['key'],$projectId,$runId,str_repeat('c',64),'v1',$xp,'2026-01-0'.($index+1).' 10:00:00']);
        $keyForXp[$xp]=$project['key'];
    }

    $top=profile_top_projects(skill_profile_for($achiever)['completions'],PROFILE_PROJECTS_CARD);
    ok(count($top)===PROFILE_PROJECTS_CARD,'the card keeps only the top four projects');
    ok(array_map('intval',array_column($top,'xp'))===[300,200,160,120],'they are the four highest awards, best first');
    ok(!in_array($keyForXp[40],array_column($top,'learning_key'),true),'a low-scoring completion stays out of the card');

    $profile=member_public_profile($achiever);
    ob_start(); profile_projects_section($profile); $card=(string)ob_get_clean();
    ok(str_contains($card,'profile-projects'),'the profile has its own completed-projects card');
    ok(str_contains($card,'پروژه‌های تکمیل‌شده'),'the card is titled with what it shows');
    ok(substr_count($card,'class="pf-project"')===PROFILE_PROJECTS_CARD,'the card renders exactly the top projects');
    ok(str_contains($card,'همهٔ پروژه‌های تکمیل‌شده'),'and links to the full list');

    $tab=profile_activity_tabs($achiever,'projects',1,false);
    ok(substr_count($tab,'class="pf-project"')===PROFILE_PROJECTS_TAB,'the tab lists only the top six');
    ok(str_contains($tab,'پروژهٔ برتر از'),'the tab says it is a top list, not the whole history');
    ok(!str_contains($tab,$keyForXp[40]),'the weakest completion is not printed');

    $empty=make_user('بی‌پروژه');
    ob_start(); profile_projects_section(member_public_profile($empty)); $emptyCard=(string)ob_get_clean();
    ok(str_contains($emptyCard,'هنوز پروژهٔ تأییدشده‌ای ثبت نشده است'),'a member without completions gets an empty state');
}

echo "\nthe follow control is styled wherever it is rendered\n";
{
    $views=(string)file_get_contents(ROOT.'/src/views.php');
    ok(str_contains($views,"\$path==='community/feed' || str_starts_with(\$path,'member/')"),'the feed loads the same follow stylesheet as the profile');
    ok(str_contains($views,"str_starts_with(\$path,'community/post/')) echo '<link rel=\"stylesheet\" href=\"/assets/community-profile.css"),'and so does a post page, where the control sits under the author');
    $css=(string)file_get_contents(ROOT.'/public/assets/community-profile.css');
    ok(preg_match('~\.pf-page,\s*\.profile-page,\s*\.cf-page,\s*\.cp-page\s*\{[^}]*--pf-border~',$css)===1,'the control\'s tokens are defined on every surface that shows it');
    $js=(string)file_get_contents(ROOT.'/public/assets/community-profile.js');
    ok(str_contains($js,'.cf-page'),'the in-place follow script also runs on the feed');
    ok(str_contains($js,'.cp-page'),'and on the post page');
}

echo "\nthe skill profile redesign keeps the home page's surface and motion\n";
{
    $views=(string)file_get_contents(ROOT.'/src/views.php');
    ok(str_contains($views,'skill-profile.js?v='),'the profile script is registered for member pages');
    $memberScriptLine='';
    foreach (explode("\n",$views) as $line) if (str_contains($line,'/assets/skill-profile.js?v=')) $memberScriptLine=$line;
    ok($memberScriptLine!=='' && str_contains($memberScriptLine,"preg_match('~^member/[1-9][0-9]*$~D',\$path)===1"),'the member route line loads the profile script');
    ok($memberScriptLine!=='' && !str_contains($memberScriptLine,'three-scene.js'),'the 3D scene script is no longer loaded on the member route');
    $css=(string)file_get_contents(ROOT.'/public/assets/community-profile.css');
    ok(str_contains($css,'.sp-page {'),'the redesign has its own scoped surface');
    ok(str_contains($css,'radial-gradient(ellipse 58% 44% at 88% 2%'),'the page carries the home page coloured glows');
    ok(str_contains($css,'@keyframes sp-drift'),'the drifting code chips are animated');
    ok(str_contains($css,'@keyframes sp-rise'),'the hero elements rise in on load');
    ok(str_contains($css,'@keyframes sp-line-in'),'the code lines enter one after another');
    ok(preg_match('~\.sp-hero__aside\s*\{[^}]*grid-column:\s*2~',$css)===1 && preg_match('~\.sp-hero__aside\s*\{[^}]*justify-content:\s*flex-end~',$css)===1,'the counters and follow control share the end side of the hero row');
    ok(str_contains($css,'.sp-page .profile-actions { grid-column: auto; grid-row: auto; justify-content: flex-end; }'),'the follow control sits beside the counters, not on its own row');
    ok(str_contains($css,'.sp-medal-card .profile-medal {'),'the skill medal is styled inside its own second-column card');
    ok(preg_match('~\.sp-medal-card \.profile-medal\s*\{[^}]*background:\s*none[^}]*box-shadow:\s*none~s',$css)===1,'the skill medal is not wrapped in a dark box any more');
    ok(preg_match('~\.sp-medal-card__title\s*\{[^}]*font-size:\s*clamp\(1\.4rem~',$css)===1 && preg_match('~\.sp-medal-card \.profile-medal__title\s*\{[^}]*font-size:\s*clamp\(0\.95rem[^}]*color:\s*#211b2a~',$css)===1,'the medal heading is larger while the rank title is smaller and dark on the white card');
    ok(!str_contains($css,'profile-medal__en') && !str_contains($css,'profile-featured'),'the English rank styles and featured-badge styles are gone');
    ok(preg_match('~\.profile-specialist__grid\s*\{[^}]*grid-template-columns:\s*repeat\(3,\s*minmax\(0,\s*1fr\)\)~',$css)===1,'the specialist badges sit three per row in the narrower second column');
    ok(!str_contains($css,'repeat(auto-fill, minmax(140px, 1fr))'),'the wide auto-fill badge grid is gone');
    ok(preg_match('~\.sp-about-card h2,\s*\.sp-about-card p\s*\{\s*text-align:\s*center~',$css)===1,'the about / description card is centred on the main profile page');
    ok(preg_match('~@media \(max-width: 900px\).*?\.sp-facts\s*\{[^}]*flex-wrap:\s*nowrap~s',$css)===1 && preg_match('~@media \(max-width: 900px\).*?\.sp-fact\s*\{[^}]*inline-size:\s*50%[^}]*text-align:\s*center~s',$css)===1,'the follower / following counters are half-width and centred in the responsive hero');
    ok(preg_match('~@media \(max-width: 900px\).*?\.sp-medal-card \.profile-medal\s*\{\s*display:\s*contents~s',$css)===1 && preg_match('~\.sp-medal-card__title\s*\{\s*order:\s*2~',$css)===1 && preg_match('~\.sp-medal-card \.profile-medal__copy\s*\{\s*order:\s*3~',$css)===1,'the responsive medal stacks centred: artwork, then the heading, then the medal title');
    ok(str_contains($css,'.sp-page .profile-card.sp-message {'),'the message box keeps its dark surface over the shared white card');
    ok(!str_contains($css,'.sp-code:focus-within') && !str_contains($css,'perspective(1400px)'),'the code window has no focus/transform rule that blocks scrolling');
    ok(preg_match('~\.sp-code__body\s*\{[^}]*inline-size:\s*max-content~',$css)===1,'the code body is as wide as its longest line so it scrolls horizontally');
    ok(str_contains($css,'.sp-code__scroll {') && preg_match('~\.sp-code__scroll\s*\{[^}]*direction:\s*ltr~',$css)===1,'the code scroller starts from the left, so the first line is visible on load');
    ok(!str_contains($css,'.skill-topic { text-align: center; }'),'the topic rows keep their right-aligned layout in the responsive view');
    ok(preg_match('~@media \(max-width: 900px\).*?\.sp-hero__aside \.profile-actions \.follow-form,\s*\.sp-hero__aside \.profile-actions \.follow-btn\s*\{\s*inline-size:\s*100%~s',$css)===1,'the follow form and its button span the full width in the responsive hero');
    ok(preg_match('~\.sp-message__btn\s*\{[^}]*inline-size:\s*100%~',$css)===1 && preg_match('~\.sp-message__btn\s*\{[^}]*justify-content:\s*center~',$css)===1,'the message button spans the box and is centred');
    $js=(string)file_get_contents(ROOT.'/public/assets/skill-profile.js');
    ok(str_contains($js,'data-sp-copy'),'the code window has a copy button');
    ok(str_contains($js,'data-sp-type'),'and a typing effect');
    ok(str_contains($js,'data-sp-reveal'),'cards reveal as they scroll in');
    ok(str_contains($js,'prefers-reduced-motion: reduce'),'the effects respect reduced motion');
}

echo "\nthe stylesheet and the script cover every state\n";
{
    $css=(string)file_get_contents(ROOT.'/public/assets/community-profile.css');
    ok(str_contains($css,'.follow-btn.is-following'),'the followed state has its own look');
    ok(str_contains($css,'.pf-tab.is-active'),'the open tab has its own look');
    ok(str_contains($css,'@media (max-width: 720px)'),'the lists collapse for small screens');
    ok(str_contains($css,'prefers-reduced-motion: reduce'),'motion can be turned off');
    ok(str_contains($css,'overflow-x: clip'),'the page cannot scroll sideways');
    $js=(string)file_get_contents(ROOT.'/public/assets/community-profile.js');
    ok(str_contains($js,'X-Requested-With'),'the follow request names itself');
    ok(str_contains($js,'button.disabled = true'),'the control cannot be pressed twice');
    ok(str_contains($js,'wasFollowing'),'a failed request restores the previous state');
}

echo "\n".($fail===0 ? 'ALL PASS' : 'FAILURES: '.$fail)." ($pass passed)\n";
exit($fail===0 ? 0 : 1);

/** Renders the profile page body for the checks above. */
function community_profile_page_html(array $profile,bool $own,bool $signedIn): string {
    $previous=$_GET;
    $_GET=[];
    ob_start();
    page_skill_profile($profile,$own,$signedIn);
    $html=(string)ob_get_clean();
    $_GET=$previous;
    return $html;
}
