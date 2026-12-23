<?php

/*
 * Watch & Learn starter lessons: 30 briefs, 5 per category. `php artisan lessons:generate --all`
 * (or --brief=slug) turns each brief into a lesson in `review` status: Claude writes the script and
 * questions (en + fr-CA), Gemini draws the pictures and reads the narration.
 *
 * Fields: slug (unique, matches an existing lesson on rerun), category (lesson category slug),
 * sort (order inside the category), min_age / max_age (null = no bound), topic (English: what the
 * lesson teaches and the facts it must get right). Facts here are mainstream consensus; the model
 * must not add claims beyond common, safe knowledge. A lesson only needs to teach the main points
 * in 30-180 seconds of narration: the model picks the most important facts.
 */

return [
    // Health & body
    [
        'slug' => 'brushing-teeth',
        'category' => 'health-body',
        'sort' => 1,
        'min_age' => 4,
        'max_age' => 10,
        'topic' => 'Why and how we brush our teeth. Tiny germs in the mouth (plaque) feed on sugar left on the teeth and make acids that can cause holes called cavities. Brush twice a day, in the morning and before bed, for about two minutes each time. Use a pea-sized amount of fluoride toothpaste (for children under 3, only a smear the size of a grain of rice); fluoride helps keep teeth strong. Brush every surface: front, back and the chewing tops, with gentle small circles, and along the gums. Spit out the toothpaste after brushing. Having sweet snacks and drinks less often helps teeth. Visit the dentist for check-ups.',
    ],
    [
        'slug' => 'washing-hands',
        'category' => 'health-body',
        'sort' => 2,
        'min_age' => 4,
        'max_age' => 10,
        'topic' => 'Washing hands to stop germs. Germs are too small to see and can spread from hands to the eyes, nose and mouth and make people sick. Wash hands before eating, after using the toilet, after blowing your nose, coughing or sneezing, after playing outside and after touching animals. How: wet hands with clean water, add soap, scrub all parts (palms, backs, between the fingers, thumbs and under the nails) for at least 20 seconds (about as long as humming "Happy Birthday" twice), rinse well and dry with a clean towel. Soap lifts germs and dirt off the skin so water can wash them away.',
    ],
    [
        'slug' => 'why-we-sleep',
        'category' => 'health-body',
        'sort' => 3,
        'min_age' => 5,
        'max_age' => 12,
        'topic' => 'Why sleep matters. While we sleep the body rests and grows, and the brain sorts and stores what we learned during the day. Good sleep helps us pay attention, learn, feel in a good mood and stay healthy. Children aged 6 to 12 need about 9 to 12 hours of sleep each night; younger children need even more. Good habits: go to bed at about the same time every night, a calm bedtime routine (bath, brushing teeth, a story), a dark and quiet room, and no screens for the last hour before bed because bright screens can make it harder to fall asleep.',
    ],
    [
        'slug' => 'healthy-plate',
        'category' => 'health-body',
        'sort' => 4,
        'min_age' => 5,
        'max_age' => 12,
        'topic' => 'A healthy plate. A balanced meal looks like a plate where about half is vegetables and fruits, about a quarter is whole grains (like brown rice, whole-wheat bread or oats) and about a quarter is protein foods (like beans, lentils, eggs, fish, chicken, nuts, yogurt or tofu). Eat many different colours of vegetables and fruits: different colours give the body different vitamins. Water is the best drink when thirsty. Sweets and sugary drinks are "sometimes" foods, not "every day" foods. Eating slowly and stopping when full is a good habit. No diets, no weight talk, no "good or bad" labels for people.',
    ],
    [
        'slug' => 'drinking-water',
        'category' => 'health-body',
        'sort' => 5,
        'min_age' => 5,
        'max_age' => 12,
        'topic' => 'Why our bodies need water. More than half of the human body is water. Water carries nutrients around the body, helps keep body temperature right (sweat cools us down) and helps the body get rid of waste. We lose water when we breathe, sweat and go to the toilet, so we need to drink every day. Drink water during the day and more when it is hot or when playing sports. Feeling thirsty, a dry mouth or dark yellow pee can mean the body needs more water; pale yellow pee usually means you are drinking enough. Fruits and vegetables like watermelon and cucumber also contain a lot of water. Water is the best choice instead of sugary drinks.',
    ],

    // Animals
    [
        'slug' => 'how-bees-make-honey',
        'category' => 'animals',
        'sort' => 1,
        'min_age' => 5,
        'max_age' => 12,
        'topic' => 'How honeybees make honey. Worker bees fly from flower to flower and sip a sweet liquid called nectar with their long tongue, storing it in a special honey stomach. Back at the hive they pass the nectar to other bees, who add enzymes. They put it into the wax cells of the honeycomb and fan it with their wings so water evaporates and it thickens into honey; then they seal each cell with a wax lid. Bees make honey as food for the colony for the winter. While visiting flowers, bees carry pollen from flower to flower, which helps plants make fruits and seeds (pollination). A hive has one queen who lays the eggs, many female worker bees and some male drones. Bees can sting to protect their hive, so watch them calmly from a distance.',
    ],
    [
        'slug' => 'why-cats-purr',
        'category' => 'animals',
        'sort' => 2,
        'min_age' => 5,
        'max_age' => 12,
        'topic' => 'Why cats purr. Purring is a soft rumbling sound cats make while breathing in and out, made by quickly moving muscles in the voice box (larynx). Kittens can purr when they are only a few days old, which helps them tell their mother they are fine while nursing. Cats often purr when they are relaxed and happy, for example being gently petted, but they can also purr when they are nervous, hurt or unwell, to calm themselves. So look at the whole cat: a relaxed body, slow blinking and soft eyes usually mean a happy cat; a swishing tail and flattened ears mean "leave me alone". Always pet a cat gently and let it come to you. Scientists are still studying exactly why cats purr; say so simply, and do not claim that purring heals bones.',
    ],
    [
        'slug' => 'bird-migration',
        'category' => 'animals',
        'sort' => 3,
        'min_age' => 6,
        'max_age' => 12,
        'topic' => 'How birds migrate. Many birds travel long distances every year between places where they spend the summer and nest (raise their chicks) and warmer places where they spend the winter. They move to find food and good weather: in winter, insects, seeds and open water are harder to find in cold places. Canada geese often fly in a V shape, which saves energy because each bird gets a little lift from the bird in front; they take turns leading. Birds find their way using the Sun, the stars, landmarks such as rivers, coasts and mountains, and the Earth\'s magnetic field. The Arctic tern makes the longest migration of any animal, flying from the Arctic to the Antarctic and back each year. Before the trip, birds eat a lot to store energy.',
    ],
    [
        'slug' => 'penguins',
        'category' => 'animals',
        'sort' => 4,
        'min_age' => 4,
        'max_age' => 10,
        'topic' => 'Penguins. Penguins are birds that cannot fly, but they are excellent swimmers: their wings work like flippers in the water. Almost all penguins live in the Southern Hemisphere (Antarctica, South America, southern Africa, Australia, New Zealand); there are no wild penguins at the North Pole. They eat fish, squid and small shrimp-like animals called krill. A layer of fat and tightly packed waterproof feathers keep them warm. Their black back and white belly are camouflage in the water: from above, the dark back blends with the dark sea; from below, the white belly blends with the bright surface. Emperor penguins are the biggest; the father keeps the egg warm on his feet under a fold of skin through the winter, and emperor penguins huddle together to stay warm. Penguins waddle and sometimes slide on their bellies on the ice.',
    ],
    [
        'slug' => 'amazing-octopus',
        'category' => 'animals',
        'sort' => 5,
        'min_age' => 6,
        'max_age' => 12,
        'topic' => 'The amazing octopus. An octopus is a sea animal with eight arms covered in suckers that it uses to touch, taste and grab. It has no bones, so it can squeeze through tiny gaps. An octopus has three hearts and blue blood. It can change the colour and texture of its skin in a moment to blend in with rocks and coral (camouflage). To escape, it can squirt a cloud of dark ink and jet away by pushing water out. Octopuses are clever: in experiments they can solve puzzles and open jars. They live in oceans all over the world. Keep it friendly and full of wonder (no hunting scenes).',
    ],

    // Science & nature
    [
        'slug' => 'water-cycle',
        'category' => 'science-nature',
        'sort' => 1,
        'min_age' => 6,
        'max_age' => 12,
        'topic' => 'The water cycle. The Earth uses the same water again and again. The Sun warms water in oceans, lakes and rivers and it turns into an invisible gas called water vapour that rises into the air (evaporation). High up it cools and turns into tiny droplets that make clouds (condensation). When droplets join and get heavy, they fall as rain, snow or hail (precipitation). The water flows into rivers, lakes and oceans or soaks into the ground (collection), and the cycle starts again. Plants also release water vapour from their leaves. The water you drink today may once have been in a cloud or an ocean far away.',
    ],
    [
        'slug' => 'how-plants-grow',
        'category' => 'science-nature',
        'sort' => 2,
        'min_age' => 5,
        'max_age' => 11,
        'topic' => 'How plants grow from a seed. A seed holds a tiny baby plant and food for it. With water, warmth and air it starts to grow (germination): first a root grows down to drink water, then a shoot grows up toward the light. Plants need sunlight, water, air and nutrients from the soil. Green leaves use sunlight, water and carbon dioxide from the air to make their own food (sugar); this is called photosynthesis, and it releases the oxygen we breathe. Roots hold the plant in place and take up water; the stem carries water to the leaves. Flowers can turn into fruits that hold new seeds, and the cycle begins again.',
    ],
    [
        'slug' => 'how-rainbows-form',
        'category' => 'science-nature',
        'sort' => 3,
        'min_age' => 5,
        'max_age' => 12,
        'topic' => 'How rainbows form. Sunlight looks white but is made of many colours mixed together. When sunlight shines into raindrops, the drops bend the light, it bounces off the back of the drop and bends again on the way out, and the colours spread apart. The colours always come in the same order: red, orange, yellow, green, blue, indigo and violet, with red on the outside of the arc. To see a rainbow, the Sun must be behind you and rain or mist in front of you, which is why rainbows often appear when the Sun comes out after a shower, usually in the morning or late afternoon. You can make a small rainbow with the mist from a garden hose on a sunny day. Sometimes a second, fainter rainbow appears with its colours in reverse order.',
    ],
    [
        'slug' => 'magnets',
        'category' => 'science-nature',
        'sort' => 4,
        'min_age' => 6,
        'max_age' => 12,
        'topic' => 'How magnets work. A magnet pulls on (attracts) things made of certain metals such as iron, steel and nickel, but not wood, plastic, paper, glass, aluminium cans or copper. Every magnet has two ends called poles: a north pole and a south pole. Opposite poles attract (north pulls south) and the same poles repel (push each other away). The invisible area where a magnet pushes or pulls is its magnetic field. The Earth itself acts like a giant magnet, which is why a compass needle points north and helps people find their way. Magnets are used in fridge doors, speakers, motors and toys. Safety: small magnets must never be put in the mouth or swallowed; keep them away from little children.',
    ],
    [
        'slug' => 'why-leaves-change-colour',
        'category' => 'science-nature',
        'sort' => 5,
        'min_age' => 6,
        'max_age' => 12,
        'topic' => 'Why leaves change colour in autumn. Leaves are green because they are full of chlorophyll, the green substance that uses sunlight to make food for the tree. Leaves also hold yellow and orange colours, hidden by the green in summer. In autumn the days get shorter and cooler, so many trees (like maples, oaks and birches) stop making chlorophyll; the green fades and the yellow and orange show. Some trees, like many maples, also make new red colours in autumn. Then the trees drop their leaves to save water and energy through the winter, and grow new leaves in spring. Trees like pines and spruces (evergreens) keep their needles all year. Canada is famous for its colourful maple trees in autumn.',
    ],

    // Space
    [
        'slug' => 'our-sun',
        'category' => 'space',
        'sort' => 1,
        'min_age' => 5,
        'max_age' => 12,
        'topic' => 'Our Sun. The Sun is a star, the closest star to Earth. It is a huge, very hot ball of glowing gas. It is so big that about one million Earths could fit inside it. It looks small because it is very far away: about 150 million kilometres. Its light takes about 8 minutes to reach us. The Sun gives Earth light and warmth; without it, plants could not grow and there would be no life. The Earth and the other planets travel around the Sun. Safety: never look straight at the Sun, not even with sunglasses, binoculars or a telescope, because it can hurt your eyes.',
    ],
    [
        'slug' => 'phases-of-the-moon',
        'category' => 'space',
        'sort' => 2,
        'min_age' => 6,
        'max_age' => 12,
        'topic' => 'The phases of the Moon. The Moon does not make its own light: it shines because sunlight lights it up. The Moon travels around the Earth about once a month (about 29 and a half days from one new moon to the next). As it moves, we see different amounts of its sunlit half, so its shape seems to change: new moon (we cannot see it), crescent, first quarter (half), gibbous, full moon (a full circle), then back through gibbous, last quarter and crescent. When the lit part grows it is "waxing"; when it shrinks it is "waning". The Moon always shows us the same face. The Earth\'s shadow does NOT cause the phases (that is an eclipse, which is different).',
    ],
    [
        'slug' => 'planets-of-our-solar-system',
        'category' => 'space',
        'sort' => 3,
        'min_age' => 6,
        'max_age' => 12,
        'topic' => 'The planets of our solar system. Eight planets travel around the Sun. In order from the Sun: Mercury, Venus, Earth, Mars, Jupiter, Saturn, Uranus and Neptune. The four closest (Mercury, Venus, Earth, Mars) are small and rocky. The four farthest are giants made mostly of gas or ice: Jupiter is the biggest planet; Saturn has the brightest, most famous rings (made of ice and rock); Uranus and Neptune are cold blue ice giants. Mercury is closest to the Sun, but Venus is the hottest planet because its thick clouds trap heat. Mars is called the red planet because of rusty dust. Earth is the only planet we know that has life and liquid water on its surface. Pluto is now called a dwarf planet.',
    ],
    [
        'slug' => 'day-and-night',
        'category' => 'space',
        'sort' => 4,
        'min_age' => 5,
        'max_age' => 10,
        'topic' => 'Why we have day and night. The Earth spins like a top around an imaginary line through the North and South Poles (its axis). It takes about 24 hours (one day) to turn all the way around. The Sun always lights one half of the Earth at a time. The side facing the Sun has daytime; the side facing away has night. As the Earth turns, our home moves into the sunlight (sunrise) and later out of it (sunset). The Sun seems to move across the sky, but it is really the Earth that is turning. When it is daytime in Canada, it is night on the other side of the world, for example in Australia.',
    ],
    [
        'slug' => 'astronauts-in-space',
        'category' => 'space',
        'sort' => 5,
        'min_age' => 6,
        'max_age' => 12,
        'topic' => 'Life as an astronaut in space. Astronauts travel to space on rockets and live and work on the International Space Station, a big laboratory that circles the Earth about every 90 minutes, so astronauts see about 16 sunrises a day. Everything floats on the station, so astronauts sleep in sleeping bags attached to the wall, use a special toilet that pulls waste away with air, and drink from pouches with straws. They exercise about two hours every day so their muscles and bones stay strong. Outside the station there is no air to breathe, so they wear spacesuits for spacewalks. They do science experiments to learn about living in space. Canada has astronauts too, and the Canadian robotic arm, the Canadarm2, helps on the station. Do not name any real astronaut.',
    ],

    // Safety
    [
        'slug' => 'crossing-the-street',
        'category' => 'safety',
        'sort' => 1,
        'min_age' => 4,
        'max_age' => 10,
        'topic' => 'Crossing the street safely. Young children should always cross with a grown-up and hold hands. Cross at a crosswalk or at a corner with traffic lights when you can. Stop at the edge of the sidewalk (the curb). Look left, look right and look left again, and listen for cars; keep looking while you cross. At traffic lights, wait for the walk signal and still check that cars have stopped. Walk, do not run, and go straight across. Try to make eye contact with drivers so you know they see you. Never cross from between parked cars. Put away phones and take off headphones while crossing. Wear bright clothes, and reflective strips when it is dark.',
    ],
    [
        'slug' => 'fire-safety',
        'category' => 'safety',
        'sort' => 2,
        'min_age' => 5,
        'max_age' => 12,
        'topic' => 'Fire safety at home. Matches, lighters and candles are tools for grown-ups only; if you find matches or a lighter, tell an adult. Smoke alarms beep loudly to warn us early about smoke; families test them every month. Make a family escape plan with two ways out of each room and a meeting place outside, and practise it. If the smoke alarm sounds, get out fast and stay out: do not stop for toys, and never hide under a bed or in a closet. If there is smoke, get low and crawl under it, where the air is cleaner. Touch a closed door with the back of your hand; if it is hot, use another way out. Once outside, call 911 (in Canada and the United States) or ask a neighbour to call. If your clothes catch fire: stop, drop to the ground, cover your face and roll. Firefighters are helpers: do not hide from them. Keep it calm and reassuring, never scary: no flames around people, no injuries.',
    ],
    [
        'slug' => 'safe-with-trusted-adults',
        'category' => 'safety',
        'sort' => 3,
        'min_age' => 6,
        'max_age' => 12,
        'topic' => 'Staying safe: trusted adults and simple rules (gentle and reassuring, never frightening). Most people are kind, and a few simple rules keep us safe. Trusted adults are grown-ups you know well who keep you safe, like parents, family members, teachers or the adult in charge; you can always talk to them. Always ask a parent or the adult in charge before going anywhere with anyone. If someone you do not know offers you a ride or a treat, or asks you for help, say "No", walk away and tell a trusted adult; grown-ups ask other grown-ups for help, not children. If you are home without a grown-up, do not open the door to anyone you do not know, and never tell a caller you are alone. Do not share your address, school or passwords with strangers, online or in person. If you get lost in a store, stay where you are or ask a store worker or a parent with children for help. Learn a parent\'s phone number by heart. In an emergency, call 911 (Canada and the United States). Secrets that make you feel worried should always be told to a trusted adult; happy surprises like a birthday gift are fine. No scary scenes, no villains, no details of harm.',
    ],
    [
        'slug' => 'sun-safety',
        'category' => 'safety',
        'sort' => 4,
        'min_age' => 4,
        'max_age' => 12,
        'topic' => 'Sun safety. Sunshine is great for playing outside, but the Sun\'s invisible ultraviolet (UV) rays can burn the skin, even on cloudy days and on snow. Protect your skin: put on sunscreen with SPF 30 or more about 15 minutes before going out, cover all skin that shows (ears, nose, the back of the neck), and put more on every two hours and after swimming or sweating. Wear a wide-brimmed hat, sunglasses that block UV rays, and light clothes that cover the arms and legs. Play in the shade, especially in the middle of the day (about 11 a.m. to 3 p.m.) when the Sun is strongest. Drink water when it is hot. Never look straight at the Sun.',
    ],
    [
        'slug' => 'bike-helmet',
        'category' => 'safety',
        'sort' => 5,
        'min_age' => 5,
        'max_age' => 12,
        'topic' => 'Bike helmet and riding safely. Always wear a helmet when riding a bike, scooter or skateboard: it protects your head and brain if you fall. A helmet fits well when it sits level on the head and covers the forehead (about two finger widths above the eyebrows), the side straps make a V shape under each ear, and the chin strap is snug with room for just one finger. Replace a helmet after a crash. Riding safely: check the brakes and tires before riding, wear bright clothes and use lights and reflectors in the dark, ride on the right side of the road in the same direction as cars (as in Canada and the United States), stop and look at driveways and intersections, use hand signals, and keep both hands on the handlebars. Young children ride with a grown-up, on paths or in parks.',
    ],

    // Everyday skills
    [
        'slug' => 'saving-money',
        'category' => 'everyday-skills',
        'sort' => 1,
        'min_age' => 6,
        'max_age' => 12,
        'topic' => 'Saving money. Money is used to buy things we need (like food and a warm coat) and things we want (like a toy). Needs come first. Saving means keeping some money for later instead of spending it all now. Set a goal (for example a book or a ball), find out how much it costs and save a little every time you get money, like an allowance or a gift. A simple plan is three jars: one for spending, one for saving and one for sharing or giving. A piggy bank at home or a savings account at a bank keeps money safe; a bank may even pay a little extra called interest. Waiting and saving feels great when you reach your goal. Before buying, ask: "Do I need it or do I just want it?" Use only made-up amounts in examples; no brands, no real companies. Pictures must not show numbers on coins or bills.',
    ],
    [
        'slug' => 'recycling',
        'category' => 'everyday-skills',
        'sort' => 2,
        'min_age' => 5,
        'max_age' => 12,
        'topic' => 'Reduce, reuse, recycle. Much of what we throw away can have a second life. Reduce: use less, for example a reusable water bottle and lunch box. Reuse: use things again, like jars for storage, or give clothes and toys you have outgrown to others. Recycle: put clean paper, cardboard, many plastic bottles and containers, metal cans and glass jars in the recycling bin so they can be turned into new things; rinse containers first. Food scraps and peels can be composted into rich soil for gardens, where there is a compost bin. What goes in the bin is different from town to town, so check the local rules with a grown-up. Batteries and electronics never go in the garbage or the recycling bin: they go to special drop-off places. Keep it practical and positive: no guilt and no activism.',
    ],
    [
        'slug' => 'telling-time',
        'category' => 'everyday-skills',
        'sort' => 3,
        'min_age' => 5,
        'max_age' => 9,
        'topic' => 'Telling time on a clock with hands. A clock face has the numbers 1 to 12 around it. The short hand is the hour hand: it shows the hour. The long hand is the minute hand: it shows the minutes. There are 60 minutes in an hour, and the minute hand goes all the way around once every hour. When the minute hand points straight up at the 12, it is "o\'clock" (for example, the short hand on the 3 means 3 o\'clock). When the minute hand points at the 6, it is half past (30 minutes past the hour). Each number the minute hand moves on is 5 more minutes: at the 3 it is quarter past (15 minutes past) and at the 9 it is quarter to (15 minutes before the next hour). There are 24 hours in a day; the hour hand goes around twice a day: a.m. is from midnight to noon, p.m. is from noon to midnight. Pictures cannot show numbers: show clock faces with only small dots or lines for the hours and describe the hands\' positions in words.',
    ],
    [
        'slug' => 'kindness-and-good-manners',
        'category' => 'everyday-skills',
        'sort' => 4,
        'min_age' => 4,
        'max_age' => 10,
        'topic' => 'Kindness and good manners. Good manners are small, kind habits that make everyone feel good. Say "please" when you ask for something, "thank you" when someone helps you or gives you something, and "sorry" when you make a mistake. Say "hello" and "goodbye" and look at people when they talk to you. Take turns and share when playing. Listen without interrupting and wait for your turn to speak. Hold the door for someone, help clear the table, and invite someone who is playing alone to join in. Cover your mouth with your elbow when you cough or sneeze. Kind words and actions make friends and make home and school happier. Keep it universal and simple.',
    ],
    [
        'slug' => 'how-mail-travels',
        'category' => 'everyday-skills',
        'sort' => 5,
        'min_age' => 6,
        'max_age' => 12,
        'topic' => 'How a letter travels by mail. To send a letter, put it in an envelope, write the address of the person receiving it in the middle, your own return address in the top left corner, and stick a stamp in the top right corner: the stamp pays for the trip. In Canada, the address includes a postal code (letters and numbers like A1A 1A1) that helps sort the mail quickly. Drop the letter in a mailbox or at a post office. The mail is collected and brought to a big sorting centre, where machines read the addresses and sort letters by where they are going. Trucks, trains and planes carry the mail to a sorting centre near the address. Then a letter carrier delivers it to the home or to a community mailbox. A letter can take a few days to arrive. Pictures cannot show writing: blank envelopes, plain stamps, plain vehicles and mailboxes, no logos and no real postal company names.',
    ],
];
