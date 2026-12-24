<?php
declare(strict_types=1);

require __DIR__.'/bootstrap.php';
require __DIR__.'/booking.php';
require __DIR__.'/catalogue.php';
require __DIR__.'/customer.php';
require __DIR__.'/cancellation.php';
require __DIR__.'/notifications.php';
require __DIR__.'/reports.php';

function jsonReply(array $payload,int $status=200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
function apiError(int $status,string $message): never
{
    jsonReply(['ok'=>false,'error'=>$message],$status);
}
function sessionQuotes(int $id,int $spots): array
{
    $session=row('SELECT * FROM vw_community_sessions WHERE booking_id=? AND '.JOINABLE,[$id]);
    if (alreadyJoined($id)) apiError(409,'You already have spots in this game.');
    if (!$session || $spots>$session['remaining_spots']) apiError(409,'Requested spots are unavailable.');
    $fee=joinFee($session,$spots);
    if ($fee<=0) apiError(409,'A joining fee is unavailable.');
    return ['booking_id'=>$id,'spots'=>$spots,'fee'=>$fee,'quote'=>saveQuote('join',['id'=>$id,'spots'=>$spots,'fee'=>$fee])];
}
function runApi(string $resource): never
{
    try {
        $method=$_SERVER['REQUEST_METHOD'];
        $methods=in_array($resource,['bookings','join-session','notifications','cancellations'],true)?['GET','POST']:['GET'];
        if (!in_array($method,$methods,true)) {
            header('Allow: '.implode(', ',$methods)); apiError(405,'Unsupported method.');
        }
        validateFields($_GET);
        $user=currentUser();
        $protected=in_array($resource,['bookings','join-session','notifications','cancellations','reports'],true);
        if ($protected && !$user) apiError(401,'Sign in to continue.');
        if ($resource==='reports' && $user['role']!=='admin') apiError(403,'Administrator access required.');
        if (in_array($resource,['bookings','join-session','cancellations'],true) && $user['role']!=='customer') apiError(403,'Customer access required.');
        if ($method==='POST') {
            if (!hash_equals(token(),$_SERVER['HTTP_X_CSRF_TOKEN']??'')) apiError(403,'Invalid CSRF token.');
            if (strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE']??'')[0]))!=='application/json') apiError(415,'Send application/json.');
            $body=file_get_contents('php://input',false,null,0,4097);
            if (strlen($body)>4096) apiError(413,'Request too large.');
            $input=json_decode($body,true,16,JSON_THROW_ON_ERROR);
            if (!is_array($input) || count($input)!==1) apiError(400,'Supply one value.');
            if ($resource==='notifications') {
                markRead((int)$user['user_id'],positive($input['id']??null));
                jsonReply(['ok'=>true]);
            }
            if (!is_string($input['quote']??null)) apiError(400,'Supply a server-issued quote.');
            if ($resource==='cancellations') jsonReply(['ok'=>true,'data'=>cancelWithQuote((int)$user['user_id'],$input['quote'])]);
            $data=settleQuote((int)$user['user_id'],$input['quote'],$resource==='bookings'?'create':'join');
            jsonReply(['ok'=>true,'data'=>['booking_id'=>(int)$data['booking_id']]],200);
        }
        switch ($resource) {
            case 'sports': $data=sports(); break;
            case 'formats':
                $sport=positive($_GET['sport']??null);
                $data=rows("SELECT g.format_id,g.format_name,g.min_players,g.target_players AS format_maximum,
                    f.facility_id,LEAST(g.target_players,f.max_capacity) AS maximum_spots,
                    IF(f.max_capacity=g.min_players,g.min_players,g.min_players+1) AS minimum_limit
                    FROM game_formats g JOIN facilities f USING(sport_id) JOIN sports s USING(sport_id)
                    WHERE g.sport_id=? AND g.status='active' AND f.status='active' AND s.status='active'
                    AND f.booking_mode IN ('both','community') AND f.max_capacity>=g.min_players
                    ORDER BY g.format_id,f.facility_id",[$sport]);
                break;
            case 'facilities':
                $sport=isset($_GET['sport'])?positive($_GET['sport']):0;
                $data=rows("SELECT f.*,s.sport_name FROM facilities f JOIN sports s USING(sport_id)
                    WHERE f.status='active' AND s.status='active' AND (?=0 OR f.sport_id=?) ORDER BY f.facility_name",[$sport,$sport]);
                break;
            case 'availability':
                if (!in_array($_GET['type']??'private',['private','community'],true)) apiError(400,'Invalid booking type.');
                $data=bookingQuote($_GET);
                foreach ($data as &$offer) {
                    if ($user && $user['role']==='customer') $offer['quote']=saveQuote('create',$offer);
                }
                unset($offer); break;
            case 'community':
                $data=openGames($_GET); break;
            case 'cancellations':
                $uid=(int)$user['user_id'];
                $data=cancellationQuote(customerBooking(positive($_GET['id']??null),$uid),$uid,positive($_GET['spots']??1));
                break;
            case 'bookings': $data=myBookings((int)$user['user_id'],$_GET['status']??''); break;
            case 'join-session': $data=sessionQuotes(positive($_GET['id']??null),positive($_GET['spots']??null)); break;
            case 'notifications':
                $uid=$user['user_id'];
                $data=['unread'=>(int)row('SELECT COUNT(*) AS n FROM notifications WHERE user_id=? AND is_read=0',[$uid])['n'],
                    'items'=>rows('SELECT notification_id,booking_id,message,is_read,sent_at FROM notifications WHERE user_id=? ORDER BY sent_at DESC,notification_id DESC LIMIT 100',[$uid])]; break;
            case 'reports':
                $data=reportData(dateRange()); unset($data['reports']); break;
            default: apiError(404,'Unknown endpoint.');
        }
        $payload=['ok'=>true,'data'=>$data];
        if ($user) $payload['csrf_token']=token();
        jsonReply($payload);
    } catch (DomainException|JsonException $ex) {
        apiError(400,$ex->getMessage());
    } catch (PDOException $ex) {
        if ($ex->getCode()==='45000') apiError(409,$ex->errorInfo[2]??'Reservation conflict.');
        if (in_array($ex->errorInfo[1]??0,[1205,1213],true)) apiError(409,'Concurrent update. Check your records and retry the same quote.');
        error_log('ArenaOS API database error '.$ex->getCode());
        apiError(503,'Database service unavailable.');
    } catch (Throwable $ex) {
        error_log('ArenaOS API error '.$ex::class);
        apiError(500,'Unable to complete this request.');
    }
}
