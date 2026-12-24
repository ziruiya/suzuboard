<?php

namespace App\Console\Commands;

use App\Models\Plan;
use App\Models\ServerGroup;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Business plans batch 3: idempotently create the 「业务套餐-独享整机」
 * plan and its template group, OFF-SALE (show=0, sell=0). Run once at
 * deploy time; per D08 the plan only opens for sale once the in-panel
 * relay is ready. Kept out of the migration on purpose: seeding rows
 * into the plan / server-group tables from a migration would shift the early
 * auto-increment ids (plan 6 was created the same operational way).
 */
class MachinePlanSeed extends Command
{
    protected $signature = 'suzu:machine-plan-seed';
    protected $description = 'Create the dedicated-VPS plan (业务套餐-独享整机) + template group, off-sale, idempotently';

    public const PLAN_NAME = '业务套餐-独享整机';
    public const TEMPLATE_GROUP_NAME = '业务-整机模板';

    public static function planContent(): string
    {
        return implode("\n", [
            '业务套餐-独享整机',
            '¥299/月｜无月度流量额度（适用公平使用限速）｜专属 VPS 人工交付',
            '适合需要独立运行环境、专属代理节点，并希望减少与其他客户共享服务器资源的业务用户。',
            '套餐包含：独享 VPS 1 台（为您单独采购、部署并分配，不与其他客户共用该 VPS 实例）；专属代理线路 3 条（三种不同协议，均位于您所选地区的这台 VPS 上）；全部当前可用、按套餐授权的 VIP 共享线路。',
            '流量说明：本套餐不设月度流量额度；同时适用全站公平使用政策——任一账户在滚动 24 小时内累计流量超过 10 GiB（10,737,418,240 字节）时，系统自动将该账户的连接速率限制为最高 100 KiB/s（102,400 字节/秒），限速持续 24 小时、期满自动复评，用量回落后自动恢复。本套餐不是"无限速"产品。',
            '可选部署地区：韩国、日本、新加坡、美国、德国、英国、台湾、香港。购买时选择一个地区，整台机器归您一人独享。',
            '与独享端口有什么区别？独享端口套餐是在共享服务器上为您分配专属入口端口及主备线路；独享整机套餐为您单独分配一台 VPS 实例和专属节点，不与其他客户共用这台 VPS。',
            '开通与交付：本套餐采用人工采购与自动化部署相结合的方式，交付期限为付款确认后 72 小时内（包含采购时间）。交付完成以专属 VPS 上线、节点连接通过验收、客户订阅可正常使用为准。若超过 3 小时仍未交付，我们会主动通知您当前进度，并提供以下选择：继续等待原地区部署；免费改选其他当前可供应地区。超过 72 小时仍未交付的，同样可以选择继续等待或免费换区。（本站全部套餐一经购买不设退款，本套餐同样适用；不设退款不影响我们继续完成交付的责任。）',
            '服务边界：本套餐不提供 VPS root 或系统管理员权限，VPS 由我们负责运维；不承诺自动故障切换或备援，单机故障可能造成服务中断；不承诺固定 IP 不变，更换机器或地区时出口 IP 与连接参数可能变化；不提供独享物理服务器（本套餐为虚拟服务器实例，并非物理裸金属）、VPS 所有权转移、指定云服务商或永久不变的硬件规格。',
            '续费与到期：套餐计费周期自实际交付日起算。有效期内正常续费，优先保留原 VPS 与节点配置。套餐到期后停止连接权限，原 VPS 最多保留 48 小时供续费恢复；超过保留期未续费，服务器将进入资源回收流程，原 VPS、IP 和节点配置不再保证保留。',
            '推荐设备上限为 2 台，最终以购买页实际配置为准。',
        ]);
    }

    public function handle(): int
    {
        $result = DB::transaction(function () {
            $group = ServerGroup::where('name', self::TEMPLATE_GROUP_NAME)->first();
            if (!$group) {
                $group = new ServerGroup();
                $group->name = self::TEMPLATE_GROUP_NAME;
                $group->save();
            }

            $plan = Plan::where('name', self::PLAN_NAME)->first();
            if (!$plan) {
                $plan = Plan::create([
                    'group_id' => $group->id,
                    'transfer_enable' => 0,
                    'name' => self::PLAN_NAME,
                    'speed_limit' => null,
                    'show' => false,
                    'sort' => 7,
                    'renew' => true,
                    'content' => self::planContent(),
                    'prices' => [Plan::PERIOD_MONTHLY => 299],
                    'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
                    'capacity_limit' => null,
                    'sell' => false,
                    'device_limit' => 2,
                    'business_tier' => 'machine',
                    'machine_region_required' => 1,
                ]);
                return ['created', $plan->id, $group->id];
            }

            if ((int) $plan->group_id !== (int) $group->id) {
                // Name collision with a plan that was created by hand
                // (or for another group): never overwrite its content.
                return ['conflict', $plan->id, $group->id];
            }

            // Idempotent content repair; show/sell remain untouched.
            $plan->business_tier = 'machine';
            $plan->machine_region_required = 1;
            $plan->content = self::planContent();
            $plan->transfer_enable = 0;
            $plan->save();
            return ['exists', $plan->id, $group->id];
        });

        if ($result[0] === 'conflict') {
            $this->error("machine plan name collision: plan_id={$result[1]} is not in template group {$result[2]} — refusing to overwrite a plan that is not in the template group");
            return self::FAILURE;
        }
        $this->info("machine plan {$result[0]}: plan_id={$result[1]} template_group_id={$result[2]} (off-sale)");
        return self::SUCCESS;
    }
}
