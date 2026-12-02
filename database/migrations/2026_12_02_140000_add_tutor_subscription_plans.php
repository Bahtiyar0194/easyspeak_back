<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Тарифы репетитора (for_tutor = 1) — пока копия тарифов школы с пометкой
 * «(репетитор)» в названии; цены и состав редактируются потом.
 * Репетиторы, уже зарегистрированные на тарифе школы, переходят на его копию
 */
class AddTutorSubscriptionPlans extends Migration
{
    public function up()
    {
        DB::statement("ALTER TABLE types_of_subscription_plans ADD for_tutor TINYINT(1) NOT NULL DEFAULT 0 AFTER white_label");

        $suffix = [1 => ' (репетитор)', 2 => ' (репетитор)']; // lang_id: kk, ru
        $map = [];

        foreach (DB::table('types_of_subscription_plans')->where('for_tutor', 0)->orderBy('subscription_plan_id')->get() as $plan) {
            $copy = (array) $plan;
            unset($copy['subscription_plan_id']);
            $copy['for_tutor'] = 1;
            $copy['created_at'] = now();
            $copy['updated_at'] = now();
            $newId = DB::table('types_of_subscription_plans')->insertGetId($copy);
            $map[$plan->subscription_plan_id] = $newId;

            foreach (DB::table('types_of_subscription_plans_lang')->where('subscription_plan_id', $plan->subscription_plan_id)->get() as $lang) {
                DB::table('types_of_subscription_plans_lang')->insert([
                    'subscription_plan_name' => $lang->subscription_plan_name . ($suffix[$lang->lang_id] ?? ' (tutor)'),
                    'subscription_plan_id' => $newId,
                    'lang_id' => $lang->lang_id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        foreach ($map as $schoolPlan => $tutorPlan) {
            DB::table('schools')->where('is_tutor', 1)->where('subscription_plan_id', $schoolPlan)
                ->update(['subscription_plan_id' => $tutorPlan]);
        }
    }

    public function down()
    {
        $tutorPlans = DB::table('types_of_subscription_plans')->where('for_tutor', 1)->pluck('subscription_plan_id');
        $defaultPlan = DB::table('types_of_subscription_plans')->where('for_tutor', 0)->orderBy('subscription_plan_id')->value('subscription_plan_id');

        DB::table('schools')->whereIn('subscription_plan_id', $tutorPlans)->update(['subscription_plan_id' => $defaultPlan]);
        DB::table('types_of_subscription_plans_lang')->whereIn('subscription_plan_id', $tutorPlans)->delete();
        DB::table('types_of_subscription_plans')->whereIn('subscription_plan_id', $tutorPlans)->delete();
        DB::statement("ALTER TABLE types_of_subscription_plans DROP COLUMN for_tutor");
    }
}
