<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            AdminSeeder::class,
            AssessmentSeeder::class,
            LearningMaterialSeeder::class,
            ArticleSeeder::class,
            VideoSeeder::class,
            FlyerSeeder::class,
            WebinarSeeder::class,
            SurveyQuestionSeeder::class,
            // PB009: harus setelah seeder konten karena artikel/materi/flyer ikut diimpor.
            KnowledgeBaseSeeder::class,
        ]);
    }
}
