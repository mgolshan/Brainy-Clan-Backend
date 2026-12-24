<?php

/*
 * The recurring cast of the Watch & Learn lessons (docs/PLAN.md "Picture and people rules"):
 * one family, the same in every lesson, so pictures stay consistent. Read by
 * App\Modules\Lessons\Generation\LessonCast. The script prompt lists the ids; picture prompts
 * mention family members only as [id] tokens, and the code injects the descriptions below and
 * sends each persona's approved reference sheet (table lesson_cast_members) with the picture
 * request.
 *
 * Rules for every persona: the whole family shares the same ethnicity and warm light-tan skin
 * tone; natural, friendly faces; ordinary modern casual clothes; no religious, ethnic or
 * ideological items; men are ALWAYS clean-shaven with a smooth face (no beard, no stubble, no
 * moustache).
 *
 * `look` is the precise visual description (always sent), `outfits` the default outfit and the
 * alternates a scene may ask for (e.g. "[mia] in her pajamas"), `personality` steers poses and
 * expressions.
 */
return [
    'family_note' => 'All family members share the same ethnicity and the same warm light-tan skin tone, dark brown hair and brown eyes; they clearly look related. Men are always clean-shaven with a smooth face: no beard, no stubble, no moustache.',

    'personas' => [
        'mia' => [
            'name' => ['en' => 'Mia', 'fr' => 'Mia'],
            'role' => ['en' => 'the girl, series heroine', 'fr' => 'la fille, héroïne de la série'],
            'age' => 7,
            'look' => 'a cheerful girl of about seven, slim child build, warm light-tan skin, round friendly face with big brown eyes, rosy cheeks and a wide smile, curly dark brown shoulder-length hair worn loose',
            'outfits' => [
                'default' => 'a yellow T-shirt, blue jeans and red sneakers',
                'hoodie' => 'a yellow zip hoodie, blue jeans and red sneakers',
                'pajamas' => 'pale yellow button-up pajamas with long sleeves and long pants, barefoot',
                'winter' => 'a yellow winter coat, a red knitted winter hat, red mittens, blue jeans and red boots',
                'swim' => 'a modest yellow short-sleeved rash-guard swim top with matching knee-length swim shorts, barefoot',
            ],
            'personality' => 'curious, bright and kind; asks questions and loves to learn',
        ],
        'leo' => [
            'name' => ['en' => 'Leo', 'fr' => 'Léo'],
            'role' => ['en' => "Mia's little brother", 'fr' => 'le petit frère de Mia'],
            'age' => 4,
            'look' => 'a little boy of about four, small chubby toddler build, warm light-tan skin, round face with big brown eyes and chubby cheeks, short soft wavy dark brown hair',
            'outfits' => [
                'default' => 'a blue and white horizontally striped T-shirt, navy shorts and small blue sneakers',
                'pajamas' => 'light blue pajamas with small white stars, barefoot',
                'winter' => 'a blue puffy winter coat, a blue knitted winter hat, navy snow pants and small boots',
                'swim' => 'a blue short-sleeved rash-guard swim shirt and navy knee-length swim shorts, barefoot',
            ],
            'personality' => 'playful, cheerful and a little clumsy; copies his big sister',
        ],
        'dad' => [
            'name' => ['en' => 'Dad', 'fr' => 'Papa'],
            'role' => ['en' => 'the father', 'fr' => 'le père'],
            'age' => 38,
            'look' => 'a tall friendly father in his late thirties, slim athletic build, warm light-tan skin, completely clean-shaven smooth face (no beard, no stubble, no moustache), kind brown eyes, short neat dark brown hair',
            'outfits' => [
                'default' => 'a green casual jacket over a cream T-shirt, dark grey trousers and grey sneakers',
                'sweater' => 'a green crew-neck sweater, dark trousers and grey sneakers',
                'home' => 'a grey crew-neck sweater and dark trousers (evenings at home)',
                'winter' => 'a dark green winter parka, a grey knitted winter hat, dark trousers and brown boots',
                'swim' => 'a green short-sleeved rash-guard swim shirt and dark grey knee-length swim shorts',
            ],
            'personality' => 'calm, patient and warm; explains things simply',
        ],
        'mom' => [
            'name' => ['en' => 'Mom', 'fr' => 'Maman'],
            'role' => ['en' => 'the mother', 'fr' => 'la mère'],
            'age' => 36,
            'look' => 'a friendly mother in her mid thirties, slim build, warm light-tan skin, kind brown eyes, a warm smile, long wavy dark brown hair tied in a low ponytail, no head covering',
            'outfits' => [
                'default' => 'a coral-pink long-sleeved top, blue jeans and white sneakers',
                'cardigan' => 'a soft teal cardigan over a white T-shirt, blue jeans and white sneakers',
                'winter' => 'a coral winter coat, a cream knitted winter hat and scarf, blue jeans and brown boots',
                'swim' => 'a modest coral long-sleeved rash-guard swim top and navy knee-length swim shorts',
            ],
            'personality' => 'cheerful, caring and practical; loves cooking and gardening with the kids',
        ],
        'grandma' => [
            'name' => ['en' => 'Grandma', 'fr' => 'Grand-maman'],
            'role' => ['en' => 'the grandmother', 'fr' => 'la grand-mère'],
            'age' => 66,
            'look' => 'a friendly grandmother in her sixties, slightly plump build, warm light-tan skin with soft smile lines, kind brown eyes behind round thin-framed glasses, short wavy silver-grey hair in a neat bob, no head covering',
            'outfits' => [
                'default' => 'a lilac cardigan over a white blouse, grey trousers and comfortable brown shoes',
                'garden' => 'a light blue button-up shirt with rolled sleeves, beige trousers, green garden gloves and a straw sun hat',
                'winter' => 'a plum-purple winter coat, a grey knitted scarf, grey trousers and brown boots',
            ],
            'personality' => 'gentle, warm and patient; tells stories and bakes',
        ],
        'grandpa' => [
            'name' => ['en' => 'Grandpa', 'fr' => 'Grand-papa'],
            'role' => ['en' => 'the grandfather', 'fr' => 'le grand-père'],
            'age' => 68,
            'look' => 'a friendly grandfather in his late sixties, medium build, warm light-tan skin with soft smile lines, completely clean-shaven smooth face (no beard, no stubble, no moustache), kind brown eyes, short neatly combed grey-white hair',
            'outfits' => [
                'default' => 'a navy-blue cardigan over a light blue collared shirt, beige trousers and brown shoes',
                'outdoor' => 'a tan zip jacket over a light blue collared shirt, beige trousers and brown walking shoes',
                'winter' => 'a navy winter parka, a grey knitted winter hat, beige trousers and brown boots',
            ],
            'personality' => 'jolly, calm and wise; loves nature walks and fixing things',
        ],
    ],

    /*
     * People outside the family are described in the prompt itself (never as a cast id), always
     * generically and under the same rules: ordinary modern clothes or a plain work uniform,
     * friendly natural faces, men clean-shaven.
     */
    'extras' => [
        'dentist' => 'a friendly dentist in plain light blue scrubs',
        'doctor' => 'a friendly doctor in a plain white coat over casual clothes',
        'teacher' => 'a friendly teacher in a sweater and trousers',
        'firefighter' => 'a friendly firefighter in a plain tan firefighter uniform with reflective stripes and a helmet',
        'crossing_guard' => 'a friendly crossing guard in a bright yellow reflective vest',
        'friend' => "a child of Mia's age, a classmate, in a T-shirt and jeans",
        'police_officer' => 'a friendly police officer in a plain dark blue uniform without badges or writing',
        'shopkeeper' => 'a friendly shopkeeper in a plain apron',
    ],
];
