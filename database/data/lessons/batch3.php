<?php

/*
 * Watch & Learn lessons, batch 3: 24 briefs, 4 per category, continuing the sort order of
 * batch2.php (9-12). `php artisan lessons:generate --briefs=batch3 --all` generates only these;
 * `--all` alone runs starter.php, batch2.php, then this file. Same fields and fact rules as
 * starter.php: mainstream consensus only, the model picks the most important facts for 30-180 seconds.
 */

return [
    // Health & body
    [
        'slug' => 'how-the-heart-works',
        'category' => 'health-body',
        'sort' => 9,
        'min_age' => 5,
        'max_age' => 10,
        'topic' => 'How the heart works. The heart is a strong muscle about the size of your fist, inside the chest, a little to the left of the middle, protected by the ribs. It pumps blood all day and all night, even while we sleep, without us having to think about it. Blood carries oxygen from the lungs and food (nutrients) to every part of the body through tubes called blood vessels: arteries carry blood away from the heart and veins bring it back. The "lub-dub" sound of a heartbeat is made by little doors inside the heart (valves) closing. You can feel your heartbeat as a pulse on the inside of your wrist or on the side of your neck. When we run and play, the heart beats faster to send more oxygen to the muscles; when we rest, it slows down. A doctor listens to the heart with a stethoscope. Keep your heart healthy with active play every day, healthy food and good sleep. Pictures: friendly and simple (a child feeling her pulse, a doctor with a stethoscope, a simple cartoon view of the body with the heart in the chest); no blood, no realistic organs, no hospital scenes.',
    ],
    [
        'slug' => 'journey-of-food',
        'category' => 'health-body',
        'sort' => 10,
        'min_age' => 6,
        'max_age' => 11,
        'topic' => 'The journey of food through the body (digestion). Digestion starts in the mouth: the teeth chew food into small pieces and saliva (spit) makes it soft and wet. When we swallow, the food goes down a tube called the oesophagus (the food pipe), whose muscles squeeze it down to the stomach. The stomach mixes and churns the food with strong juices for a few hours until it becomes a thick, mushy paste. Next comes the small intestine, a long, coiled tube (about 6 metres long in a grown-up, folded up inside the belly); there the useful parts of the food (nutrients) pass into the blood, which carries them all over the body for energy and growing. Then the large intestine takes water back from what is left, and the leftover waste leaves the body when we go to the toilet. The whole trip often takes a day or longer. Helpful habits: chew well and eat slowly, drink water, and eat fruits, vegetables and whole grains, whose fibre helps food move along. Light, friendly tone, nothing gross. Pictures: a simple, friendly cartoon diagram of the body or a family meal; no toilet scenes, no realistic organs.',
    ],
    [
        'slug' => 'lungs-and-breathing',
        'category' => 'health-body',
        'sort' => 11,
        'min_age' => 5,
        'max_age' => 10,
        'topic' => 'Our lungs and breathing. We breathe in air through the nose or mouth; it goes down the windpipe (trachea) into two lungs inside the chest, protected by the ribs. The lungs take oxygen from the air and pass it into the blood, which carries it to the whole body; when we breathe out, we get rid of a gas called carbon dioxide that the body does not need. A big flat muscle under the lungs, the diaphragm, moves down to pull air in and moves up to push air out: put your hands on your belly and feel it rise when you breathe in. Tiny hairs and sticky mucus inside the nose catch dust and germs. We breathe all the time without thinking about it, even while we sleep, and we breathe faster when we run and play because the muscles need more oxygen. Slow, deep breaths can help us feel calm. Green plants and trees give off oxygen. Keep your lungs healthy: play actively, enjoy fresh air and stay away from smoke. Pictures: friendly and simple (children breathing in fresh air outside, blowing bubbles, a simple cartoon view of the chest); no realistic organs.',
    ],
    [
        'slug' => 'our-amazing-skin',
        'category' => 'health-body',
        'sort' => 12,
        'min_age' => 5,
        'max_age' => 10,
        'topic' => 'Our amazing skin. Skin is the biggest organ of the body: it covers us from head to toe. It protects the inside of the body like a coat: it keeps germs out, keeps water in and helps protect us from the sun. Skin helps keep the body at the right temperature: when we are hot, we sweat and the sweat cools us as it dries; when we are cold, tiny bumps called goosebumps can appear. Skin can feel touch, heat, cold and pain, which warns us about danger. Skin can fix itself: after a small scrape, a scab forms like a natural bandage while new skin grows underneath, so do not pick it; keep small cuts clean and cover them with a bandage. The skin makes new cells all the time and tiny old flakes fall off without us noticing. The lines on our fingertips make fingerprints, and nobody else has the same fingerprints, not even identical twins. Take care of your skin: wash with soap and water, use sunscreen on sunny days, and wear mittens and a hat in the cold. Pictures: friendly and simple (washing hands, a bandage on a knee, a magnifying glass over a fingertip); no blood, no injuries.',
    ],

    // Animals
    [
        'slug' => 'owls',
        'category' => 'animals',
        'sort' => 9,
        'min_age' => 5,
        'max_age' => 10,
        'topic' => 'Owls. Owls are birds, and most owls are awake and hunt at night (they are nocturnal), but a few, like the snowy owl, also hunt in daylight. Their very big eyes help them see in dim light. An owl cannot move its eyes in their sockets, so it turns its whole head instead: it can turn its head about three-quarters of the way around (about 270 degrees). Owls have excellent hearing: the round, flat feathers of their face (the facial disc) gather sounds like a dish, and in many owls one ear is a little higher than the other, which helps them find a mouse even under snow. Soft, fringed feathers let owls fly almost silently. They eat mice, voles, insects and other small animals; they swallow small prey whole and later cough up a little pellet of the fur and bones they cannot digest. The "ears" of the great horned owl are only tufts of feathers; its real ears are hidden on the sides of its head. The white snowy owl lives in the Arctic and is the official bird of Quebec. Baby owls are called owlets. Keep it friendly and full of wonder: no hunting close-ups.',
    ],
    [
        'slug' => 'busy-ants',
        'category' => 'animals',
        'sort' => 10,
        'min_age' => 5,
        'max_age' => 10,
        'topic' => 'Busy ants. Ants are insects: like all insects, they have six legs, three body parts and two feelers (antennae). Ants live together in big groups called colonies, in nests such as anthills, tunnels under the ground or old wood. A colony has a queen who lays the eggs, and many worker ants (all female) who find food, take care of the young, build and clean the nest and protect it. Ants grow in four stages: egg, larva, pupa and adult. Ants talk to each other mostly with smells: an ant that finds food leaves a scent trail on the way home, and other ants follow it, which is why you often see ants walking in a line; they also touch antennae. Ants are very strong for their size and can carry things many times heavier than their own body. Leafcutter ants carry pieces of leaves to their nest and use them to grow a kind of fungus that they eat. Ants live on every continent except Antarctica. They help nature by mixing and airing the soil and by cleaning up crumbs and dead insects. Some ants can bite or sting, so watch them without touching and do not disturb an anthill. Keep it friendly and full of wonder.',
    ],
    [
        'slug' => 'sea-turtles',
        'category' => 'animals',
        'sort' => 11,
        'min_age' => 5,
        'max_age' => 10,
        'topic' => 'Sea turtles. Sea turtles are reptiles that live in the ocean. They breathe air, so they swim up to the surface to breathe, and they can stay underwater for a long time while resting. Instead of feet they have flippers for swimming, and unlike many land turtles they cannot pull their head and legs inside their shell. A mother sea turtle comes out of the sea onto a sandy beach, often the same beach where she hatched, digs a nest in the sand at night with her flippers, lays about 100 round eggs, covers them with sand and goes back to the sea. About two months later the baby turtles (hatchlings) break out of their eggs, dig their way up, usually at night, and crawl toward the brightest part of the horizon, which is the sea. Sea turtles travel very long distances across the oceans. The leatherback is the biggest sea turtle; it eats jellyfish, and in summer some leatherbacks swim to the cold waters off Canada\'s Atlantic coast. Green sea turtles eat sea grass and seaweed. People help sea turtles by keeping beaches clean and turning off bright beach lights at night during nesting season. Keep it friendly and full of wonder; no hunting, no injured animals.',
    ],
    [
        'slug' => 'animals-in-winter',
        'category' => 'animals',
        'sort' => 12,
        'min_age' => 5,
        'max_age' => 10,
        'topic' => 'How animals get through the winter (in Canada). Winter is cold and food is hard to find, so animals have clever ways to get through it. Some birds fly south (migration; mention it only briefly). Some animals hibernate: they go into a very deep sleep-like rest; their heart beats very slowly, they breathe slowly, their body cools down and they live on the fat stored in their body. Groundhogs, many bats and chipmunks hibernate (chipmunks wake up from time to time to eat food they stored). Black bears spend the winter resting in a den for months without eating, and mother bears even have their tiny cubs in the den. The wood frog can partly freeze in winter and thaw out and hop away in spring. Other animals store food: squirrels bury nuts and seeds, and beavers store branches underwater next to their lodge. Some animals change their coat: the snowshoe hare and the Arctic fox turn white to hide in the snow, and many animals grow thicker fur. Others stay active all winter: deer and moose find food under the snow, and chickadees fluff up their feathers to keep warm. Pictures: snowy Canadian forest scenes with friendly animals.',
    ],

    // Science & nature
    [
        'slug' => 'why-we-have-seasons',
        'category' => 'science-nature',
        'sort' => 9,
        'min_age' => 7,
        'max_age' => 12,
        'topic' => 'Why we have seasons. The Earth travels around the Sun once a year, and it is tilted: its axis (the imaginary line from the North Pole to the South Pole) leans a little to one side, always in the same direction. Because of this tilt, for part of the year our half of the Earth (the Northern Hemisphere, where Canada is) leans toward the Sun: the Sun climbs high in the sky, its light hits us more directly and the days are long, so it is summer. Six months later our half leans away from the Sun: the Sun stays low, its light is more spread out and the days are short, so it is winter. Spring and autumn come in between. Seasons are NOT caused by the Earth being closer to or farther from the Sun; in fact, the Earth is closest to the Sun in early January, during our winter. The Southern Hemisphere has the opposite seasons: when it is winter in Canada, it is summer in Australia. Near the equator it is warm all year. In Canada, the longest day of the year is around June 21 and the shortest around December 21. Pictures: the Earth clearly tilted the same way at every point of its path around the Sun, sunny summer and snowy winter scenes; no text, no labels, no arrows with writing.',
    ],
    [
        'slug' => 'floating-and-sinking',
        'category' => 'science-nature',
        'sort' => 10,
        'min_age' => 5,
        'max_age' => 10,
        'topic' => 'Floating and sinking. Whether something floats or sinks does not depend only on how heavy it is, but on how heavy it is for its size: a big log floats while a small pebble sinks. Water pushes up on everything put into it (this push is called buoyancy); if the water pushes up enough, the object floats. Shape matters too: a ball of modelling clay sinks, but the same clay shaped into a little boat floats, because the boat shape pushes aside more water. That is how huge ships made of steel can float: their hollow, wide hull is full of air. Ice floats on water, which is why ice cubes bob at the top of a drink. Salt water helps things float better than fresh water: an egg sinks in a glass of tap water but floats if you stir in lots of salt. Life jackets help people float because they are full of light material that water easily holds up. Try it with a grown-up and a tub of water: guess first whether a spoon, an apple, a cork, a coin or a toy will float or sink, then test it; that is how scientists work. Pictures: a tub or sink of water with everyday objects, a toy boat, a big ship at sea; no text.',
    ],
    [
        'slug' => 'rocks-and-minerals',
        'category' => 'science-nature',
        'sort' => 11,
        'min_age' => 6,
        'max_age' => 11,
        'topic' => 'Rocks and minerals. The outer layer of the Earth (the crust) is made of rock, and rocks are made of minerals, natural solid materials. Rocks are grouped into three kinds by how they form. Igneous rocks form when melted rock (magma or lava) cools and hardens, like granite and basalt; pumice is an igneous rock so full of tiny air holes that it can float on water. Sedimentary rocks form when layers of sand, mud and bits of shells settle and are pressed together over a very long time, like sandstone and limestone; fossils are often found in them. Metamorphic rocks form when rocks deep underground are changed by great heat and pressure: limestone can become marble. Over very long times, rocks slowly change from one kind to another (the rock cycle). Some well-known minerals: quartz, one of the most common minerals; salt, a mineral we eat; diamond, the hardest natural mineral; and graphite, the soft grey material in pencils, which is made of carbon, just like diamond. Scientists who study rocks are called geologists. Collecting rocks with a magnifying glass is a fun hobby (ask a grown-up where it is allowed). Pictures: colourful rock and mineral samples, a child with a magnifying glass on a nature walk; no text.',
    ],
    [
        'slug' => 'solids-liquids-gases',
        'category' => 'science-nature',
        'sort' => 12,
        'min_age' => 5,
        'max_age' => 10,
        'topic' => 'Solids, liquids and gases. Everything around us is made of matter, and matter is usually found in three states. A solid keeps its own shape: a block, a rock, an ice cube. A liquid flows and takes the shape of its container, but keeps the same amount: water, milk, juice. A gas spreads out to fill all the space it can and is often invisible: the air we breathe is a mix of gases, and a balloon is filled with gas. Matter can change from one state to another when it is heated or cooled. Ice melts into water when it warms up, and water freezes into ice at 0 degrees Celsius. When water is heated, it slowly evaporates into an invisible gas called water vapour, and at 100 degrees Celsius it boils. When water vapour cools, it turns back into tiny drops of water (condensation): that is why drops appear on the outside of a cold glass on a warm day. Butter and chocolate melt in the warmth and become solid again in the fridge. Boiling water and hot stoves are for grown-ups only. Pictures: ice cubes melting in a glass, a puddle, a balloon, drops on a cold glass, chocolate melting in the sun; no text, no thermometer numbers.',
    ],

    // Space
    [
        'slug' => 'mars-the-red-planet',
        'category' => 'space',
        'sort' => 9,
        'min_age' => 6,
        'max_age' => 11,
        'topic' => 'Mars, the red planet. Mars is the fourth planet from the Sun, right after Earth. It looks red because its ground is covered in rusty, iron-rich dust. Mars is about half as wide as Earth. It is very cold, and its air is very thin and mostly carbon dioxide, so people could not breathe there. A day on Mars is a little longer than on Earth (about 24 hours and 40 minutes), but a year on Mars lasts about 687 Earth days, almost two of our years. Mars has two small moons, Phobos and Deimos. It has the biggest volcano in the whole solar system, Olympus Mons, more than twice as tall as Mount Everest, the tallest mountain on Earth. There is frozen water in the ice caps at its north and south poles, and huge dust storms can sometimes cover the whole planet. Gravity on Mars is only about one third of Earth\'s, so you could jump about three times higher. No person has been to Mars yet, but robot explorers called rovers drive across it, take pictures and study its rocks. Do not name any space agency, company or country; pictures without flags, logos or writing.',
    ],
    [
        'slug' => 'comets-and-meteors',
        'category' => 'space',
        'sort' => 10,
        'min_age' => 6,
        'max_age' => 11,
        'topic' => 'Comets, asteroids and shooting stars. A comet is like a giant dirty snowball of ice, dust and rock that travels around the Sun, coming from the far, cold edges of the solar system. When a comet comes close to the Sun, some of its ice turns to gas and it grows a glowing, fuzzy head and long tails that always point away from the Sun. Halley\'s Comet can be seen from Earth about every 76 years; it will come back around the year 2061. Asteroids are rocky or metal objects that travel around the Sun; most of them are in the asteroid belt between Mars and Jupiter. A "shooting star" is not a star at all: it is a meteor, a streak of light made when a tiny piece of space rock or dust, often smaller than a grain of sand, rushes into the air around the Earth and burns up very high in the sky. A piece that is big enough to reach the ground is called a meteorite. Meteor showers happen when the Earth passes through the trail of dust left by a comet: the Perseids, in mid-August, are a great shower to watch on summer nights in Canada. To watch, go somewhere dark with a grown-up, lie back and let your eyes get used to the dark; no telescope is needed. Calm and full of wonder, nothing scary (no impacts, no dinosaurs).',
    ],
    [
        'slug' => 'first-moon-landing',
        'category' => 'space',
        'sort' => 11,
        'min_age' => 6,
        'max_age' => 12,
        'topic' => 'The first Moon landing (plain historical facts, told neutrally). On July 16, 1969, a giant rocket launched the Apollo 11 mission with three American astronauts: Neil Armstrong, Buzz Aldrin and Michael Collins. After about four days of travel, on July 20, 1969, Armstrong and Aldrin landed on the Moon in a small spacecraft called the lunar module, named Eagle, while Collins kept circling the Moon in the main spacecraft, Columbia. Neil Armstrong was the first person ever to step onto the Moon, and he said: "That\'s one small step for man, one giant leap for mankind." Buzz Aldrin joined him soon after. The Moon has no air, so they wore spacesuits with their own air supply; the ground is covered in grey dust and craters. The Moon\'s gravity is about one sixth of Earth\'s, so the astronauts could hop and bounce. They collected Moon rocks for scientists to study and did experiments. Their footprints are still there, because there is no wind or rain on the Moon to wipe them away. People all around the world watched on television. All three astronauts came back safely on July 24, 1969, splashing down in the Pacific Ocean. Between 1969 and 1972, twelve astronauts walked on the Moon. No politics, no comparisons between countries; pictures without flags, logos or writing.',
    ],
    [
        'slug' => 'what-is-gravity',
        'category' => 'space',
        'sort' => 12,
        'min_age' => 6,
        'max_age' => 11,
        'topic' => 'What is gravity? Gravity is an invisible pull: everything that has mass pulls on everything else, and the bigger and heavier something is, the stronger its pull. The Earth is so big that its gravity keeps our feet on the ground, makes a dropped ball fall down and holds the air and the oceans around the planet. A famous story says the scientist Isaac Newton started thinking about gravity when he saw an apple fall from a tree, more than 300 years ago. On Earth, a feather falls more slowly than a hammer only because air slows the feather down; on the Moon, where there is no air, an astronaut dropped a hammer and a feather together in 1971 and they hit the ground at the same time. The Moon is smaller than the Earth, so its gravity is weaker (about one sixth): you could jump about six times higher there. The Sun\'s gravity keeps the Earth and the other planets travelling around it, and the Earth\'s gravity keeps the Moon travelling around us. The Moon\'s gravity pulls on the oceans and helps make the tides. Astronauts float on the space station not because there is no gravity there, but because they and the station are falling around the Earth together. Pictures without flags, logos or writing.',
    ],

    // Safety
    [
        'slug' => 'meeting-dogs-safely',
        'category' => 'safety',
        'sort' => 9,
        'min_age' => 4,
        'max_age' => 9,
        'topic' => 'Meeting dogs safely (calm and positive: most dogs are friendly). Before petting a dog, always ask your grown-up and the dog\'s owner; if they say no, that is okay. Let the dog come to you and sniff your hand first, then pet it gently on its back or the side of its shoulder, not on top of its head or its face. Never bother a dog that is eating, sleeping, chewing a toy or taking care of puppies, and never pull its ears or tail. Many dogs do not like hugs, so show love with gentle pats instead. Dogs tell us how they feel with their body: a relaxed, wiggly dog is happy; a dog that growls, shows its teeth, goes stiff, tucks its tail or turns away wants to be left alone, so walk away calmly. If a dog without an owner comes toward you, do not run or scream: stand still like a tree, keep your hands by your sides, look down at your feet and wait until it goes away, then walk away slowly; tell a grown-up. If a dog ever knocks you over, curl up like a rock and cover your head and neck with your arms. Pictures: only friendly, relaxed dogs; no bites, no frightening dogs.',
    ],
    [
        'slug' => 'electricity-safety',
        'category' => 'safety',
        'sort' => 10,
        'min_age' => 5,
        'max_age' => 10,
        'topic' => 'Being safe with electricity (calm and simple). Electricity gives us light, heat and power for the fridge, the computer and many other things, but it can hurt badly (an electric shock) or start a fire, so we follow a few rules. Never put fingers or anything else (a fork, a key, a toy) into an electrical outlet or a toaster. Keep electricity and water apart: dry your hands before touching plugs and switches, and never use electrical things near a bathtub, sink or pool. Unplug by holding the plug, not by pulling the cord, and tell a grown-up if you see a damaged cord or an outlet that sparks, smells like burning or feels hot. Plugging and unplugging big appliances is a job for grown-ups. Small round button batteries must never go in the mouth: if someone swallows one, tell a grown-up right away. Outside, stay far away from power lines: never climb a power pole or a tree near power lines, fly kites only in open fields far from wires, and stay away from fenced electrical boxes with warning signs. If you see a power line on the ground, stay far away, tell a grown-up, and call 911 in an emergency (Canada and the United States). During a thunderstorm, go indoors. Pictures: no sparks on people, no injuries, no writing on signs.',
    ],
    [
        'slug' => 'staying-safe-online',
        'category' => 'safety',
        'sort' => 11,
        'min_age' => 6,
        'max_age' => 11,
        'topic' => 'Staying safe online (gentle and reassuring, never frightening). The internet is great for learning, games, videos and talking with family, and a few rules keep it fun. Use tablets and computers with a grown-up\'s permission, following your family\'s rules, in a room where your family is nearby. Keep private information private: never share your full name, address, school, phone number or photos of yourself online without asking a grown-up first, and share passwords only with your parents. People online are not always who they say they are, so only chat with people you know in real life, and never agree to meet someone you only know online. Do not click on pop-ups, ads or links or download anything without asking a grown-up. If anything online makes you feel scared, worried, uncomfortable or confused, or someone is mean to you, stop, turn off the screen or close it, and tell a trusted grown-up; you will not be in trouble. Be kind online, just like in person. Balance screen time with playing outside, reading and family time, and put screens away before bed. No brand names, no apps, no games named; pictures of plain devices with blank or softly glowing screens, no writing or icons.',
    ],
    [
        'slug' => 'car-safety',
        'category' => 'safety',
        'sort' => 12,
        'min_age' => 4,
        'max_age' => 10,
        'topic' => 'Safe in the car (calm and positive). Buckle up on every ride, even short ones, and stay buckled until the car has stopped and a grown-up says it is time to get out. Children ride in a car seat or a booster seat until the adult seat belt fits them properly, usually when they are about 145 centimetres tall (about 4 feet 9 inches); the rules are a little different from place to place, so the grown-ups check them. A seat belt fits well when the lap part sits low across the hips, not the tummy, and the shoulder part crosses the middle of the chest and shoulder, not the neck; never put the shoulder belt behind your back or under your arm. Children under 13 are safest in the back seat. Help the driver concentrate: use a calm voice, keep your hands, feet and toys to yourself and do not throw things. Get out on the sidewalk side, away from traffic. Cars are not for playing in or around, and children never stay alone in a car. In a parking lot, hold a grown-up\'s hand: drivers backing up may not see small children. Pictures: ordinary family car without logos, children in booster seats in the back seat with belts across the chest and hips; no crashes.',
    ],

    // Everyday skills
    [
        'slug' => 'getting-ready-for-school',
        'category' => 'everyday-skills',
        'sort' => 9,
        'min_age' => 5,
        'max_age' => 9,
        'topic' => 'Getting ready for school. A little planning the night before makes mornings calm and easy. Pack your school bag the evening before: lunch box and water bottle, homework and library books, pencil case, indoor shoes if your school uses them, and any notes for your grown-ups (and give them the notes from school). Check the weather and lay out your clothes: in winter, a warm coat, a hat, mittens, snow pants and boots; on rainy days, a raincoat. Put your backpack by the door so you cannot forget it. Pack it smartly: heavy things go closest to your back, wear it on both shoulders, and only carry what you need so it is not too heavy. A simple morning routine helps: wake up, use the toilet and wash your hands and face, get dressed, eat a good breakfast, brush your teeth and put on your coat and shoes. A checklist with little pictures can help you remember every step. Getting to bed on time makes the morning easier too. Pictures: a tidy bedroom, a backpack by the door, a family breakfast; no writing on checklists (use small pictures).',
    ],
    [
        'slug' => 'writing-a-thank-you-card',
        'category' => 'everyday-skills',
        'sort' => 10,
        'min_age' => 5,
        'max_age' => 10,
        'topic' => 'Making a thank-you card. A thank-you card tells someone that you noticed and liked what they did for you, like giving you a present or helping you, and it makes both of you feel happy. A good thank-you card has a few simple parts: a greeting with the person\'s name (Dear Grandma), a thank-you for the exact thing (thank you for the puzzle), a sentence about why you like it or how you are using it (I finished it with Leo), something kind (I hope I see you soon) and a goodbye with your name (Love, Mia). Send it soon, while the gift or the help is fresh in everyone\'s mind. You can decorate the card with a drawing, stickers or a picture of you using the gift. Younger children can draw the picture and ask a grown-up to help with the words. You can also say thank you in person, on the phone or on a video call. (How mail travels is another lesson; do not explain envelopes and stamps.) Pictures cannot show writing: show blank or decorated cards with drawings, crayons and markers, and happy people receiving a card; no letters or words.',
    ],
    [
        'slug' => 'caring-for-a-pet',
        'category' => 'everyday-skills',
        'sort' => 11,
        'min_age' => 5,
        'max_age' => 10,
        'topic' => 'Caring for a pet. A pet such as a dog, cat, fish, rabbit or hamster is a member of the household that depends on us every day for many years, and children can help take care of it with a grown-up. Pets need fresh, clean water at all times and the right pet food in the right amount; people food is not for pets, and some foods, like chocolate and grapes, can make dogs very sick. Pets need a clean home: cleaning the litter box, the cage or the fish tank is done with a grown-up. Dogs need walks and play every day, and cats and other pets love to play too. Handle pets gently, let them rest when they want, and brush them to keep their fur clean. Pets visit an animal doctor (a veterinarian, or vet) for check-ups and vaccines. Wash your hands after touching pets and after cleaning up after them. Taking care of a pet means doing a little every day, and pets give lots of love back. Pictures: the family pet (a friendly dog or cat) with children helping with water, food, brushing and play; no sick or hurt animals.',
    ],
    [
        'slug' => 'from-farm-to-table',
        'category' => 'everyday-skills',
        'sort' => 12,
        'min_age' => 5,
        'max_age' => 10,
        'topic' => 'From the farm to our table: where food comes from. Most of our food starts on farms. Farmers prepare the soil, plant seeds, make sure the plants get water and harvest the crops when they are ready, often with big machines like tractors and combine harvesters. Wheat is ground into flour at a mill to make bread and pasta; the prairies of western Canada grow huge fields of wheat. Farms also grow corn, potatoes, carrots, apples and many other fruits and vegetables. On dairy farms, cows give milk, which is also made into cheese, yogurt and butter; hens on farms lay eggs. From the farm, food travels by truck and train to places like mills, bakeries and dairies, and then to grocery stores, where families buy it. Some foods, like bananas and oranges, need a warm climate and come from far away by ship and truck. In Canada, local strawberries are ready in early summer and apples in the fall; farmers\' markets sell food straight from nearby farms. You can grow a little food too, like herbs or beans in a pot on a sunny windowsill. Thank the farmers and try not to waste food. Pictures: sunny farm fields, tractors without logos, cows, hens, a market stand; no animals being harmed, no writing.',
    ],
];
