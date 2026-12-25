<?php
// At the format minimum, only courts that physically fit exactly that number qualify.
function gameLimits(array $courts,array $format): array
{
    $min=(int)$format['min_players'];
    $maximum=min(max(array_column($courts,'max_capacity')),(int)$format['target_players']);
    $fixed=in_array($min,array_column($courts,'max_capacity'),true);
    return [$min,$fixed?$min:$min+1,$maximum];
}

function gameInputs(array $format,int $min,int $low,int $max,int $spots,int $limit): void
{
    echo '<h2>'.e($format['format_name']).' · '.$min.' paid spots needed</h2><div class="inputs">';
    field('Your spots, including you','spots','number',$spots,true,['max'=>$max]);
    if ($low===$max) hidden('limit',$max);
    else field('Game limit, including your spots','limit','number',$limit,true,['min'=>$low,'max'=>$max]);
    echo '</div>';
    if ($min===$max) echo '<p>Fixed game size. All '.$min.' spots must be paid for this game to go ahead.</p>';
    else {
        echo '<p>'.($low===$max?'Limit: '.$max.' spots.':'Choose '.$low.' to '.$max.' spots.').' A higher limit lets more people share the rental. Players can take turns.</p>';
        if ($low===$min) echo '<small>Choose '.$min.' for a fixed-size court. All spots must be filled on that court.</small>';
    }
}
