<?php
declare(strict_types=1);
require dirname(__DIR__,2).(in_array('--compiled',$argv,true)?'/compat/php7/core':'').'/src/User/ProfileScoreObservation.php';
use MuchoCore\User\ProfileScoreObservation as Observation;
function event(int $seq,int $at,array $before,array $after): array {
    return ['sequence_no'=>$seq,'observed_at'=>$at,'previous_stats'=>json_encode($before),'submitted_stats'=>json_encode($after)];
}
function check(array $rows,array $signals,int $growth,string $label): void {
    $result=Observation::summarize($rows,10000);
    if ($result['signals']!==$signals || $result['new_high_water_growth']['stars']!==$growth || $result['enforcement']!==false) {
        throw new RuntimeException($label.': '.json_encode($result));
    }
    echo 'PASS '.$label.PHP_EOL;
}
$a=event(1,9500,['stars'=>0],['stars'=>100]);
$b=event(2,9600,['stars'=>100],['stars'=>1200]);
check([],[],0,'no history');
check([$b],[],0,'first observed sync is baseline');
check([$a,$b],['stars'],1100,'unusual recent growth is review only');
check([$a,event(2,9600,['stars'=>100],['stars'=>120]),event(3,9700,['stars'=>120],['stars'=>130])],[],30,'ordinary gains');
check([$a,$b,event(3,9700,['stars'=>1200],['stars'=>10]),event(4,9800,['stars'=>10],['stars'=>1200])],['stars'],1100,'restore is not double counted');
check([event(1,9500,['stars'=>1500],['stars'=>100]),event(2,9600,['stars'=>100],['stars'=>1500])],[],0,'restore existing peak');
check([event(1,9000,['stars'=>0],['stars'=>100]),$b],[],0,'offline interval is not a recent burst');
check([$a,event(3,9600,['stars'=>100],['stars'=>1200])],[],0,'sequence gap is a new baseline');
check([$a,event(2,9600,['stars'=>400],['stars'=>1500])],[],0,'external changes invalidate baseline');
check([$a,event(2,9600,['demons'=>0],['demons'=>200]),event(3,9700,['stars'=>100],['stars'=>130])],[],30,'omitted fields keep independent history');
check([$a,event(2,10001,['stars'=>100],['stars'=>9999])],[],0,'future timestamp ignored');
check([$a,event(2,9600,['stars'=>100],['stars'=>700]),event(3,9700,['stars'=>700],['stars'=>1200])],['stars'],1100,'multiple gains accumulate');
echo "MUCHOCORE_PROFILE_OBSERVATION_REVIEW_OK\n";
