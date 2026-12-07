<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ForkliftChecklistSeeder extends Seeder
{
    /**
     * @return list<array{
     *     code: string,
     *     label_id: string,
     *     label_en: string,
     *     label_ko: string,
     *     power_type: string,
     *     severity: string,
     *     sort_order: int
     * }>
     */
    public static function defaults(): array
    {
        return [
            [
                'code' => 'CHK-BRAKE',
                'label_id' => 'Rem kaki & rem parkir berfungsi baik',
                'label_en' => 'Service brake & parking brake work properly',
                'label_ko' => '풋 브레이크 및 주차 브레이크 정상 작동',
                'power_type' => 'all',
                'severity' => 'critical',
                'sort_order' => 10,
            ],
            [
                'code' => 'CHK-STEER',
                'label_id' => 'Kemudi tidak macet, oblak, atau bocor oli',
                'label_en' => 'Steering operates smoothly without play or oil leak',
                'label_ko' => '조향 장치 유격·고착·오일 누유 없음',
                'power_type' => 'all',
                'severity' => 'critical',
                'sort_order' => 20,
            ],
            [
                'code' => 'CHK-HYD',
                'label_id' => 'Sistem hidrolik, selang & silinder mast tidak bocor',
                'label_en' => 'Hydraulic hoses, mast & lift cylinders have no leaks',
                'label_ko' => '유압 호스·마스트·실린더 누유 없음',
                'power_type' => 'all',
                'severity' => 'critical',
                'sort_order' => 30,
            ],
            [
                'code' => 'CHK-FORK',
                'label_id' => 'Garpu (fork), pin pengunci & rantai mast dalam kondisi utuh',
                'label_en' => 'Fork blades, locking pins & mast chains are intact',
                'label_ko' => '포크·고정 핀·마스트 체인 손상 없음',
                'power_type' => 'all',
                'severity' => 'critical',
                'sort_order' => 40,
            ],
            [
                'code' => 'CHK-TIRE',
                'label_id' => 'Kondisi ban & baut roda kencang dan tidak rusak parah',
                'label_en' => 'Tires & wheel lug nuts are tight and undamaged',
                'label_ko' => '타이어 상태 및 휠 너트 체결 양호',
                'power_type' => 'all',
                'severity' => 'critical',
                'sort_order' => 50,
            ],
            [
                'code' => 'CHK-HORN',
                'label_id' => 'Klakson, alarm mundur & lampu kerja menyala',
                'label_en' => 'Horn, reverse alarm & work lights operate properly',
                'label_ko' => '경적·후진 경보음·작업등 정상 작동',
                'power_type' => 'all',
                'severity' => 'minor',
                'sort_order' => 60,
            ],
            [
                'code' => 'CHK-BELT',
                'label_id' => 'Sabuk pengaman & atap pelindung (overhead guard) terpasang baik',
                'label_en' => 'Seatbelt & overhead guard are intact and functional',
                'label_ko' => '안전벨트 및 헤드가드 장착·상태 양호',
                'power_type' => 'all',
                'severity' => 'critical',
                'sort_order' => 70,
            ],
            [
                'code' => 'CHK-FIRE',
                'label_id' => 'APAR mini & spion tersedia serta dalam kondisi baik',
                'label_en' => 'Fire extinguisher & mirrors are present and in good condition',
                'label_ko' => '소화기 및 백미러 비치·상태 양호',
                'power_type' => 'all',
                'severity' => 'minor',
                'sort_order' => 80,
            ],
            [
                'code' => 'CHK-ELEC-BATT',
                'label_id' => 'Konektor baterai, kabel & indikator daya aman tanpa korosi/percikan',
                'label_en' => 'Battery connector, cables & power gauge safe without corrosion',
                'label_ko' => '배터리 커넥터·케이블·잔량 게이지 부식/스파크 없음',
                'power_type' => 'electric',
                'severity' => 'critical',
                'sort_order' => 90,
            ],
            [
                'code' => 'CHK-DSL-ENG',
                'label_id' => 'Level oli mesin, air radiator & sistem bahan bakar diesel tidak bocor',
                'label_en' => 'Engine oil, coolant level & diesel fuel lines have no leaks',
                'label_ko' => '엔진오일·냉각수 및 디젤 연료 라인 누유 없음',
                'power_type' => 'diesel',
                'severity' => 'critical',
                'sort_order' => 100,
            ],
            [
                'code' => 'CHK-LPG-TANK',
                'label_id' => 'Tabung LPG terpasang kencang, selang & regulator tidak bocor gas',
                'label_en' => 'LPG cylinder clamped tightly; hose & regulator have no gas leak',
                'label_ko' => 'LPG 용기 고정 및 호스·레귤레이터 가스 누출 없음',
                'power_type' => 'lpg',
                'severity' => 'critical',
                'sort_order' => 110,
            ],
        ];
    }

    public function run(): void
    {
        $now = now();

        foreach (self::defaults() as $item) {
            $exists = DB::table('forklift_checklist_items')
                ->where('code', $item['code'])
                ->exists();

            if (! $exists) {
                DB::table('forklift_checklist_items')->insert([
                    ...$item,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }
}
