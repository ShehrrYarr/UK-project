<?php

namespace Database\Seeders;

use App\Enums\Unit;

/**
 * What the demo brand buys, cooks and sells. Every recipe line and extra names an ingredient below, and every
 * ingredient names its supplier, so a sale can be followed back to the purchase. No pork and no alcohol.
 */
final class DemoMenu
{
    /** Name => contact, email, phone, address. */
    public const SUPPLIERS = [
        'Smithfield Meats Ltd' => ['Dan Porter', 'orders@smithfieldmeats.example', '020 7946 0200', "3 Example Market\nLondon"],
        'Daily Rise Bakery' => ['Marta Nowak', 'orders@dailyrise.example', '020 7946 0210', "17 Example Lane\nLondon"],
        'Green Crate Produce' => ['Sam Okafor', 'sales@greencrate.example', '020 7946 0220', "Unit 4, Example Park\nLondon"],
        'Meadowside Dairy' => ['Ruth Ellis', 'orders@meadowside.example', '020 7946 0230', "Example Farm\nKent"],
        'Northgate Frozen Foods' => ['Imran Shah', 'orders@northgatefrozen.example', '0161 496 0240', "9 Example Way\nManchester"],
        'Capital Foodservice' => ['Helen Ward', 'sales@capitalfoodservice.example', '020 7946 0300', "22 Example Road\nLondon"],
        'Refresh Drinks Wholesale' => ['Gary Lamb', 'orders@refreshdrinks.example', '020 7946 0250', "Unit 9, Example Park\nLondon"],
    ];

    /** Supplier => ingredient => unit, allergens, pack, units in a pack, price of a pack without VAT, VAT %, days it keeps, low-stock level, packs bought, sent to each shop. */
    public const INGREDIENTS = [
        'Smithfield Meats Ltd' => [
            'Chicken Breast' => [Unit::Gram, [], 'Box 6 kg', 6000, '33.00', 0, 10, 3000, 8, 14000],
            'Chicken Wings' => [Unit::Piece, [], 'Case of 100', 100, '18.00', 0, 12, 30, 4, 100],
            'Beef Patty' => [Unit::Piece, [], 'Case of 48', 48, '28.80', 0, 60, 24, 8, 96],
            'Mini Beef Patty' => [Unit::Piece, [], 'Case of 80', 80, '24.00', 0, 60, 10, 1, 24],
            'Turkey Bacon' => [Unit::Piece, [], 'Pack of 50', 50, '9.50', 0, 21, 10, 2, 30],
        ],
        'Daily Rise Bakery' => [
            'Brioche Bun' => [Unit::Piece, ['gluten', 'eggs', 'milk'], 'Tray of 48', 48, '13.44', 0, 10, 24, 8, 120],
            'Seeded Vegan Bun' => [Unit::Piece, ['gluten', 'sesame'], 'Tray of 24', 24, '8.40', 0, 10, 6, 2, 16],
            'Mini Bun' => [Unit::Piece, ['gluten', 'eggs', 'milk'], 'Tray of 30', 30, '5.70', 0, 10, 6, 2, 20],
            'Tortilla Wrap' => [Unit::Piece, ['gluten'], 'Case of 72', 72, '9.36', 0, 30, 12, 2, 40],
            'Brownie' => [Unit::Piece, ['gluten', 'eggs', 'milk', 'soya'], 'Tray of 24', 24, '19.20', 0, 20, 5, 2, 10],
            'Cookie' => [Unit::Piece, ['gluten', 'milk', 'soya'], 'Box of 40', 40, '18.00', 0, 20, 5, 1, 12],
            'Cheesecake Slice' => [Unit::Piece, ['gluten', 'eggs', 'milk'], 'Box of 14', 14, '15.40', 0, 25, 4, 2, 10],
        ],
        'Green Crate Produce' => [
            'Lettuce' => [Unit::Gram, [], 'Box 2 kg', 2000, '5.60', 0, 9, 500, 4, 2500],
            'Tomato' => [Unit::Gram, [], 'Box 6 kg', 6000, '11.40', 0, 10, 700, 2, 3000],
            'Red Onion' => [Unit::Gram, [], 'Net 5 kg', 5000, '4.50', 0, 25, 400, 1, 1500],
            'Cucumber' => [Unit::Gram, [], 'Box 4 kg', 4000, '6.40', 0, 10, 200, 1, 1000],
            'Mushrooms' => [Unit::Gram, [], 'Box 3 kg', 3000, '9.00', 0, 9, 200, 1, 700],
            'Slaw Mix' => [Unit::Gram, [], 'Bag 2.5 kg', 2500, '5.25', 0, 9, 300, 2, 700],
            'Jalapeños' => [Unit::Gram, ['sulphites'], 'Tub 2 kg', 2000, '7.80', 0, 120, 200, 1, 600],
            'Gherkins' => [Unit::Gram, ['mustard'], 'Tub 2.5 kg', 2500, '6.50', 0, 120, 200, 1, 900],
        ],
        'Meadowside Dairy' => [
            'Cheddar Slice' => [Unit::Piece, ['milk'], 'Pack of 100', 100, '9.00', 0, 40, 30, 4, 120],
            'Swiss Cheese Slice' => [Unit::Piece, ['milk'], 'Pack of 50', 50, '6.50', 0, 40, 8, 1, 22],
            'Grated Cheddar' => [Unit::Gram, ['milk'], 'Bag 2 kg', 2000, '12.60', 0, 30, 200, 1, 700],
            'Halloumi' => [Unit::Gram, ['milk'], 'Case 2.5 kg', 2500, '24.00', 0, 60, 300, 1, 1000],
            'Milk' => [Unit::Millilitre, ['milk'], 'Crate 12 L', 12000, '10.80', 0, 10, 1500, 2, 8000],
            'Vanilla Ice Cream' => [Unit::Millilitre, ['milk'], 'Tub 4 L', 4000, '9.60', 20, 200, 1000, 3, 4000],
        ],
        'Northgate Frozen Foods' => [
            'Fries' => [Unit::Gram, [], 'Case 10 kg', 10000, '14.50', 0, 200, 5000, 6, 20000],
            'Sweet Potato Fries' => [Unit::Gram, [], 'Case 5 kg', 5000, '13.00', 0, 200, 800, 1, 2000],
            'Onion Rings' => [Unit::Gram, ['gluten'], 'Case 6 kg', 6000, '15.60', 0, 200, 600, 1, 2000],
            'Mozzarella Sticks' => [Unit::Piece, ['gluten', 'milk'], 'Case of 100', 100, '24.00', 0, 200, 15, 1, 40],
            'Breaded Fish Fillet' => [Unit::Piece, ['fish', 'gluten'], 'Case of 36', 36, '27.00', 0, 200, 6, 1, 15],
            'Fish Fingers' => [Unit::Piece, ['fish', 'gluten'], 'Case of 120', 120, '19.20', 0, 200, 16, 1, 40],
            'Falafel' => [Unit::Piece, ['sesame'], 'Case of 150', 150, '21.00', 0, 200, 20, 1, 60],
            'Plant-Based Patty' => [Unit::Piece, ['soya'], 'Case of 40', 40, '38.00', 0, 200, 5, 1, 14],
            'Churros' => [Unit::Piece, ['gluten'], 'Case of 100', 100, '22.00', 0, 200, 15, 1, 40],
        ],
        'Capital Foodservice' => [
            'Seasoned Flour' => [Unit::Gram, ['gluten'], 'Sack 10 kg', 10000, '13.50', 0, 180, 1000, 1, 4000],
            'Cooking Oil' => [Unit::Millilitre, [], 'Drum 20 L', 20000, '27.00', 0, 300, 2000, 1, 8000],
            'Mayo Sauce' => [Unit::Millilitre, ['eggs', 'mustard'], 'Tub 5 L', 5000, '11.00', 0, 120, 400, 1, 1800],
            'Garlic Mayo' => [Unit::Millilitre, ['eggs', 'mustard'], 'Tub 2.5 L', 2500, '7.50', 0, 120, 300, 1, 1000],
            'Vegan Mayo' => [Unit::Millilitre, ['mustard'], 'Bottle 1 L', 1000, '4.20', 0, 120, 100, 1, 400],
            'Burger Sauce' => [Unit::Millilitre, ['eggs', 'mustard'], 'Tub 5 L', 5000, '12.50', 0, 120, 400, 1, 1800],
            'Peri-Peri Sauce' => [Unit::Millilitre, [], 'Bottle 2 L', 2000, '8.40', 0, 150, 250, 2, 1200],
            'BBQ Sauce' => [Unit::Millilitre, [], 'Tub 2.5 L', 2500, '6.75', 0, 150, 250, 2, 650],
            'Buffalo Sauce' => [Unit::Millilitre, [], 'Bottle 2 L', 2000, '8.80', 0, 150, 150, 1, 600],
            'Korean Chilli Sauce' => [Unit::Millilitre, ['gluten', 'sesame', 'soya'], 'Bottle 1 L', 1000, '6.20', 0, 150, 100, 1, 350],
            'Tomato Ketchup' => [Unit::Millilitre, [], 'Tub 5 L', 5000, '8.00', 0, 200, 300, 1, 1200],
            'Cheese Sauce' => [Unit::Millilitre, ['milk'], 'Tub 3 L', 3000, '10.20', 0, 90, 300, 2, 750],
            'Vegan Cheese Slice' => [Unit::Piece, [], 'Pack of 50', 50, '8.50', 0, 90, 5, 1, 14],
            'Peri-Peri Seasoning' => [Unit::Gram, [], 'Tub 1 kg', 1000, '7.20', 0, 300, 40, 1, 200],
            'Cinnamon Sugar' => [Unit::Gram, [], 'Tub 1 kg', 1000, '4.50', 0, 300, 40, 1, 200],
            'Chocolate Sauce' => [Unit::Millilitre, ['milk'], 'Bottle 1 L', 1000, '4.20', 0, 200, 150, 2, 600],
            'Strawberry Sauce' => [Unit::Millilitre, [], 'Bottle 1 L', 1000, '4.10', 0, 200, 120, 1, 400],
            'Vanilla Syrup' => [Unit::Millilitre, [], 'Bottle 1 L', 1000, '5.20', 0, 300, 100, 1, 300],
            'Cookie Crumb' => [Unit::Gram, ['gluten', 'soya'], 'Bag 1 kg', 1000, '5.60', 0, 200, 100, 1, 300],
            'Coffee Beans' => [Unit::Gram, [], 'Bag 1 kg', 1000, '13.50', 0, 200, 100, 1, 400],
            'Tea Bag' => [Unit::Piece, [], 'Box of 240', 240, '6.00', 0, 300, 20, 1, 80],
            'Food Box' => [Unit::Piece, [], 'Case of 300', 300, '21.00', 20, null, 60, 3, 300],
            'Cup and Lid' => [Unit::Piece, [], 'Case of 200', 200, '16.00', 20, null, 20, 1, 60],
            'Dip Pot' => [Unit::Piece, [], 'Case of 500', 500, '12.50', 20, null, 40, 1, 150],
        ],
        'Refresh Drinks Wholesale' => [
            'Cola Can' => [Unit::Piece, [], 'Case of 24', 24, '9.60', 20, 250, 24, 5, 42],
            'Diet Cola Can' => [Unit::Piece, [], 'Case of 24', 24, '9.60', 20, 250, 12, 4, 30],
            'Orange Can' => [Unit::Piece, [], 'Case of 24', 24, '9.12', 20, 250, 8, 3, 20],
            'Lemonade Can' => [Unit::Piece, [], 'Case of 24', 24, '9.12', 20, 250, 8, 3, 20],
            'Still Water' => [Unit::Piece, [], 'Case of 24', 24, '4.80', 20, 400, 8, 2, 20],
            'Apple Juice Carton' => [Unit::Piece, [], 'Case of 24', 24, '10.80', 20, 200, 6, 3, 18],
        ],
    ];

    /** What the fresh-food suppliers bring in the middle of the week: ingredient => packs, new price of a pack. */
    public const MIDWEEK = [
        'Chicken Breast' => [2, '34.80'], 'Brioche Bun' => [2, '13.92'], 'Lettuce' => [1, '5.95'], 'Tomato' => [1, '11.70'], 'Milk' => [1, '11.10'],
    ];

    /** Sent on to each shop the same morning. */
    public const TOP_UP = ['Chicken Breast' => 5000, 'Brioche Bun' => 36, 'Lettuce' => 900, 'Tomato' => 1500, 'Milk' => 4000];

    /** Key => name, least, most, then label, price, add or remove, ingredient, amount. */
    public const GROUPS = [
        'extras' => ['Extras', 0, null, [
            ['Extra cheese', '0.80', 'add', 'Cheddar Slice', '1'], ['Extra beef patty', '2.00', 'add', 'Beef Patty', '1'],
            ['Turkey bacon', '1.20', 'add', 'Turkey Bacon', '2'], ['Jalapeños', '0.60', 'add', 'Jalapeños', '20'],
        ]],
        'chicken' => ['Add to your chicken burger', 0, null, [
            ['Extra chicken', '2.20', 'add', 'Chicken Breast', '100'], ['Extra cheese', '0.80', 'add', 'Cheddar Slice', '1'],
            ['Turkey bacon', '1.20', 'add', 'Turkey Bacon', '2'], ['Jalapeños', '0.60', 'add', 'Jalapeños', '20'],
        ]],
        'salad' => ['Leave out', 0, null, [
            ['No onions', '0', 'remove', 'Red Onion', null], ['No lettuce', '0', 'remove', 'Lettuce', null], ['No tomato', '0', 'remove', 'Tomato', null],
        ]],
        'pickles' => ['Leave out the pickles', 0, null, [
            ['No gherkins', '0', 'remove', 'Gherkins', null], ['No onions', '0', 'remove', 'Red Onion', null],
        ]],
        'mayo' => ['Leave out the mayo', 0, null, [
            ['No mayo', '0', 'remove', 'Mayo Sauce', null], ['No lettuce', '0', 'remove', 'Lettuce', null],
        ]],
        'sauce' => ['Choose a sauce', 1, 1, [
            ['Mayo', '0', 'add', 'Mayo Sauce', '25'], ['Burger sauce', '0', 'add', 'Burger Sauce', '25'], ['BBQ', '0', 'add', 'BBQ Sauce', '25'],
            ['Garlic mayo', '0', 'add', 'Garlic Mayo', '25'], ['Spicy peri-peri', '0.30', 'add', 'Peri-Peri Sauce', '25'],
        ]],
        'dip' => ['Add a sauce', 0, 2, [
            ['Ketchup', '0', 'add', 'Tomato Ketchup', '20'], ['Mayo', '0.30', 'add', 'Mayo Sauce', '20'],
            ['Garlic mayo', '0.40', 'add', 'Garlic Mayo', '20'], ['Peri-peri', '0.40', 'add', 'Peri-Peri Sauce', '20'],
        ]],
        'topping' => ['Add a topping', 0, null, [
            ['Chocolate sauce', '0.50', 'add', 'Chocolate Sauce', '20'], ['Strawberry sauce', '0.50', 'add', 'Strawberry Sauce', '20'],
            ['Cookie crumb', '0.60', 'add', 'Cookie Crumb', '10'], ['Scoop of ice cream', '1.20', 'add', 'Vanilla Ice Cream', '80'],
        ]],
        'coffee' => ['Coffee extras', 0, null, [['Extra shot', '0.50', 'add', 'Coffee Beans', '9'], ['Vanilla syrup', '0.50', 'add', 'Vanilla Syrup', '15']]],
        'tea' => ['Milk', 0, null, [['No milk', '0', 'remove', 'Milk', null]]],
    ];

    /** Category => dish => eat-in price, takeaway price, photo, description, recipe, groups. */
    public const ITEMS = [
        'Beef Burgers' => [
            'Classic Beef Burger' => ['6.95', '6.50', 'item-beef-burger', 'A single beef patty with lettuce, tomato, red onion and burger sauce.',
                ['Brioche Bun' => 1, 'Beef Patty' => 1, 'Lettuce' => 20, 'Tomato' => 30, 'Red Onion' => 10, 'Burger Sauce' => 15, 'Food Box' => 1], ['extras', 'salad']],
            'Cheeseburger' => ['7.45', '6.95', 'item-cheeseburger', 'Beef, melted cheddar, salad and ketchup.',
                ['Brioche Bun' => 1, 'Beef Patty' => 1, 'Cheddar Slice' => 1, 'Lettuce' => 20, 'Tomato' => 30, 'Red Onion' => 10, 'Tomato Ketchup' => 15, 'Food Box' => 1], ['extras', 'salad']],
            'Double Cheese Smash Burger' => ['8.95', '8.45', 'item-smash-burger', 'Two smashed beef patties with double cheddar.',
                ['Brioche Bun' => 1, 'Beef Patty' => 2, 'Cheddar Slice' => 2, 'Lettuce' => 15, 'Tomato' => 30, 'Red Onion' => 15, 'Burger Sauce' => 20, 'Food Box' => 1], ['extras', 'salad']],
            'Triple Stack Burger' => ['10.95', '10.45', 'burger-dark', 'Three patties, three slices of cheddar, gherkins and burger sauce.',
                ['Brioche Bun' => 1, 'Beef Patty' => 3, 'Cheddar Slice' => 3, 'Gherkins' => 20, 'Red Onion' => 15, 'Burger Sauce' => 25, 'Food Box' => 1], ['extras', 'pickles']],
            'Smoky BBQ Bacon Burger' => ['9.45', '8.95', 'item-bbq-burger', 'Beef, turkey bacon, cheddar, gherkins and smoky BBQ sauce.',
                ['Brioche Bun' => 1, 'Beef Patty' => 1, 'Turkey Bacon' => 2, 'Cheddar Slice' => 1, 'Gherkins' => 15, 'Red Onion' => 10, 'BBQ Sauce' => 20, 'Food Box' => 1], ['extras', 'pickles']],
            'Mushroom Swiss Burger' => ['8.95', '8.45', 'item-mushroom-burger', 'Beef under fried mushrooms, Swiss cheese and garlic mayo.',
                ['Brioche Bun' => 1, 'Beef Patty' => 1, 'Swiss Cheese Slice' => 2, 'Mushrooms' => 60, 'Garlic Mayo' => 15, 'Cooking Oil' => 5, 'Food Box' => 1], ['extras']],
            'Jalapeño Heat Burger' => ['8.95', '8.45', 'item-jalapeno-burger', 'Two patties, cheddar, jalapeños and peri-peri sauce. Hot.',
                ['Brioche Bun' => 1, 'Beef Patty' => 2, 'Cheddar Slice' => 2, 'Jalapeños' => 25, 'Lettuce' => 20, 'Mayo Sauce' => 10, 'Peri-Peri Sauce' => 15, 'Food Box' => 1], ['extras', 'mayo']],
        ],
        'Chicken Burgers' => [
            'Classic Zinger Burger' => ['7.50', '6.95', 'item-chicken-burger', 'Crispy chicken breast, cheddar, lettuce and mayo.',
                ['Brioche Bun' => 1, 'Chicken Breast' => 150, 'Seasoned Flour' => 25, 'Cheddar Slice' => 1, 'Lettuce' => 20, 'Mayo Sauce' => 15, 'Cooking Oil' => 20, 'Food Box' => 1], ['chicken', 'mayo']],
            'Peri-Peri Chicken Burger' => ['7.95', '7.45', 'item-peri-burger', 'Grilled chicken breast in peri-peri sauce with salad.',
                ['Brioche Bun' => 1, 'Chicken Breast' => 150, 'Lettuce' => 20, 'Tomato' => 30, 'Red Onion' => 10, 'Peri-Peri Sauce' => 20, 'Food Box' => 1], ['chicken', 'salad']],
            'Buffalo Chicken Burger' => ['8.25', '7.75', 'item-buffalo-burger', 'Crispy chicken tossed in hot buffalo sauce, with gherkins.',
                ['Brioche Bun' => 1, 'Chicken Breast' => 150, 'Seasoned Flour' => 25, 'Buffalo Sauce' => 25, 'Gherkins' => 15, 'Red Onion' => 10, 'Cooking Oil' => 20, 'Food Box' => 1], ['chicken', 'pickles']],
            'Korean Chicken Burger' => ['8.75', '8.25', 'item-korean-burger', 'Crispy chicken in a sweet chilli glaze with crunchy slaw.',
                ['Brioche Bun' => 1, 'Chicken Breast' => 150, 'Seasoned Flour' => 25, 'Korean Chilli Sauce' => 30, 'Slaw Mix' => 40, 'Mayo Sauce' => 15, 'Cooking Oil' => 20, 'Food Box' => 1], ['chicken']],
            'Chicken Mayo Burger' => ['6.75', '6.25', 'item-mayo-burger', 'Crispy chicken, lettuce and plenty of mayo.',
                ['Brioche Bun' => 1, 'Chicken Breast' => 120, 'Seasoned Flour' => 20, 'Lettuce' => 20, 'Mayo Sauce' => 20, 'Cooking Oil' => 20, 'Food Box' => 1], ['chicken', 'mayo']],
        ],
        'Fish and Veggie' => [
            'Crispy Fish Burger' => ['7.75', '7.25', 'item-fish-burger', 'Breaded white fish with lettuce and mayo.',
                ['Brioche Bun' => 1, 'Breaded Fish Fillet' => 1, 'Lettuce' => 20, 'Mayo Sauce' => 20, 'Cooking Oil' => 20, 'Food Box' => 1], ['mayo']],
            'Plant-Based Burger' => ['8.75', '8.25', 'item-plant-burger', 'Plant-based patty, dairy-free cheese and vegan mayo in a seeded bun.',
                ['Seeded Vegan Bun' => 1, 'Plant-Based Patty' => 1, 'Vegan Cheese Slice' => 1, 'Lettuce' => 20, 'Tomato' => 30, 'Red Onion' => 10, 'Vegan Mayo' => 15, 'Food Box' => 1], ['salad']],
            'Halloumi Burger' => ['8.25', '7.75', 'item-halloumi-burger', 'Grilled halloumi with salad and peri-peri sauce.',
                ['Brioche Bun' => 1, 'Halloumi' => 80, 'Lettuce' => 20, 'Tomato' => 30, 'Red Onion' => 10, 'Peri-Peri Sauce' => 15, 'Food Box' => 1], ['salad']],
            'Falafel Burger' => ['7.50', '6.95', 'item-falafel-burger', 'Four falafel, salad and vegan mayo in a seeded bun.',
                ['Seeded Vegan Bun' => 1, 'Falafel' => 4, 'Lettuce' => 20, 'Tomato' => 30, 'Red Onion' => 10, 'Vegan Mayo' => 20, 'Food Box' => 1], ['salad']],
        ],
        'Wraps' => [
            'Peri-Peri Chicken Wrap' => ['7.25', '6.75', 'item-wrap', 'Grilled chicken with peri-peri sauce.',
                ['Tortilla Wrap' => 1, 'Chicken Breast' => 130, 'Lettuce' => 25, 'Tomato' => 25, 'Red Onion' => 10, 'Peri-Peri Sauce' => 20, 'Food Box' => 1], ['salad']],
            'Crispy Chicken Wrap' => ['7.25', '6.75', 'item-crispy-wrap', 'Crispy chicken, lettuce and mayo.',
                ['Tortilla Wrap' => 1, 'Chicken Breast' => 120, 'Seasoned Flour' => 20, 'Lettuce' => 25, 'Mayo Sauce' => 20, 'Cooking Oil' => 20, 'Food Box' => 1], ['mayo']],
            'Cheeseburger Wrap' => ['7.50', '6.95', 'item-beef-wrap', 'Two beef patties, cheddar, gherkins and burger sauce in a wrap.',
                ['Tortilla Wrap' => 1, 'Beef Patty' => 2, 'Cheddar Slice' => 2, 'Gherkins' => 15, 'Red Onion' => 10, 'Burger Sauce' => 20, 'Food Box' => 1], ['pickles']],
            'Falafel Wrap' => ['6.95', '6.45', 'item-falafel-wrap', 'Four falafel, salad and vegan mayo.',
                ['Tortilla Wrap' => 1, 'Falafel' => 4, 'Lettuce' => 25, 'Tomato' => 25, 'Red Onion' => 10, 'Vegan Mayo' => 20, 'Food Box' => 1], ['salad']],
        ],
        'Chicken' => [
            'Chicken Bites' => ['4.50', '4.25', 'item-chicken-bites', 'Six bites with a sauce of your choice.',
                ['Chicken Breast' => 120, 'Seasoned Flour' => 25, 'Cooking Oil' => 20, 'Food Box' => 1], ['sauce']],
            'Chicken Tenders' => ['5.50', '5.25', 'item-tenders', 'Four large tenders with a sauce of your choice.',
                ['Chicken Breast' => 160, 'Seasoned Flour' => 30, 'Cooking Oil' => 25, 'Food Box' => 1], ['sauce']],
            'BBQ Wings' => ['5.95', '5.50', 'item-bbq-wings', 'Six wings in sticky BBQ sauce.',
                ['Chicken Wings' => 6, 'BBQ Sauce' => 40, 'Cooking Oil' => 25, 'Food Box' => 1], []],
            'Buffalo Wings' => ['5.95', '5.50', 'wings', 'Six wings in hot buffalo sauce.',
                ['Chicken Wings' => 6, 'Buffalo Sauce' => 40, 'Cooking Oil' => 25, 'Food Box' => 1], []],
        ],
        'Sides' => [
            'Fries' => ['3.00', '2.75', 'item-fries', 'Skin-on fries.', ['Fries' => 180, 'Cooking Oil' => 15, 'Food Box' => 1], ['dip']],
            'Cheesy Fries' => ['3.95', '3.60', 'item-cheesy-fries', 'Fries under melted cheddar.', ['Fries' => 200, 'Grated Cheddar' => 50, 'Cooking Oil' => 15, 'Food Box' => 1], ['dip']],
            'Loaded Fries' => ['4.95', '4.50', 'item-loaded-fries', 'Fries with cheese sauce and red onion.', ['Fries' => 220, 'Cheese Sauce' => 60, 'Red Onion' => 10, 'Cooking Oil' => 20, 'Food Box' => 1], []],
            'Peri-Peri Fries' => ['3.50', '3.20', 'item-peri-fries', 'Fries tossed in peri-peri seasoning.', ['Fries' => 180, 'Peri-Peri Seasoning' => 4, 'Cooking Oil' => 15, 'Food Box' => 1], ['dip']],
            'Sweet Potato Fries' => ['3.95', '3.60', 'item-sweet-potato-fries', 'Crisp outside, soft inside.', ['Sweet Potato Fries' => 180, 'Cooking Oil' => 15, 'Food Box' => 1], ['dip']],
            'Onion Rings' => ['3.75', '3.45', 'item-onion-rings', 'Eight battered rings.', ['Onion Rings' => 120, 'Cooking Oil' => 15, 'Food Box' => 1], ['dip']],
            'Mozzarella Sticks' => ['4.75', '4.45', 'item-mozzarella-sticks', 'Five breaded sticks of mozzarella.', ['Mozzarella Sticks' => 5, 'Cooking Oil' => 20, 'Food Box' => 1], ['dip']],
            'Coleslaw' => ['2.25', '1.95', 'item-coleslaw', 'Cabbage, carrot and red onion in mayo.', ['Slaw Mix' => 90, 'Mayo Sauce' => 20, 'Food Box' => 1], []],
            'Side Salad' => ['3.25', '2.95', 'salad', 'Lettuce, tomato, cucumber and red onion.', ['Lettuce' => 50, 'Tomato' => 40, 'Cucumber' => 40, 'Red Onion' => 10, 'Food Box' => 1], []],
        ],
        'Salads' => [
            'Grilled Chicken Salad' => ['8.25', '7.75', 'item-chicken-salad', 'Grilled chicken breast on a full salad with garlic mayo.',
                ['Chicken Breast' => 140, 'Lettuce' => 90, 'Tomato' => 60, 'Cucumber' => 50, 'Red Onion' => 15, 'Garlic Mayo' => 25, 'Food Box' => 1], []],
            'Halloumi Salad' => ['8.25', '7.75', 'item-halloumi-salad', 'Grilled halloumi on a full salad with peri-peri dressing.',
                ['Halloumi' => 90, 'Lettuce' => 90, 'Tomato' => 60, 'Cucumber' => 50, 'Red Onion' => 15, 'Peri-Peri Sauce' => 20, 'Food Box' => 1], []],
        ],
        'Kids' => [
            'Mini Cheeseburger' => ['4.25', '3.95', 'item-mini-burger', 'A small burger with cheddar and ketchup.', ['Mini Bun' => 1, 'Mini Beef Patty' => 1, 'Cheddar Slice' => 1, 'Tomato Ketchup' => 10, 'Food Box' => 1], []],
            'Fish Fingers' => ['4.25', '3.95', 'item-fish-fingers', 'Four fish fingers with ketchup.', ['Fish Fingers' => 4, 'Tomato Ketchup' => 15, 'Cooking Oil' => 15, 'Food Box' => 1], []],
        ],
        'Desserts' => [
            'Chocolate Brownie' => ['3.50', '3.25', 'item-brownie', 'Served warm with chocolate sauce.', ['Brownie' => 1, 'Chocolate Sauce' => 15, 'Food Box' => 1], ['topping']],
            'Chocolate Chip Cookie' => ['1.95', '1.75', 'item-cookie', 'Soft in the middle, with big chocolate chunks.', ['Cookie' => 1], []],
            'Strawberry Cheesecake' => ['3.95', '3.65', 'item-cheesecake', 'A slice of vanilla cheesecake with strawberry sauce.', ['Cheesecake Slice' => 1, 'Strawberry Sauce' => 20, 'Food Box' => 1], []],
            'Churros' => ['4.25', '3.95', 'item-churros', 'Five churros in cinnamon sugar with chocolate sauce.', ['Churros' => 5, 'Cinnamon Sugar' => 8, 'Chocolate Sauce' => 30, 'Cooking Oil' => 15, 'Food Box' => 1], []],
            'Strawberry Sundae' => ['3.95', '3.65', 'item-sundae', 'Two scoops of vanilla ice cream with strawberry sauce.', ['Vanilla Ice Cream' => 160, 'Strawberry Sauce' => 30, 'Cup and Lid' => 1], ['topping']],
        ],
        'Milkshakes' => [
            'Vanilla Shake' => ['4.50', '4.25', 'item-shake-vanilla', 'Vanilla ice cream blended with cold milk.', ['Vanilla Ice Cream' => 160, 'Milk' => 180, 'Vanilla Syrup' => 20, 'Cup and Lid' => 1], ['topping']],
            'Strawberry Shake' => ['4.50', '4.25', 'item-shake-strawberry', 'Vanilla ice cream, milk and strawberry.', ['Vanilla Ice Cream' => 160, 'Milk' => 180, 'Strawberry Sauce' => 30, 'Cup and Lid' => 1], ['topping']],
            'Chocolate Shake' => ['4.50', '4.25', 'item-shake-chocolate', 'Vanilla ice cream, milk and chocolate.', ['Vanilla Ice Cream' => 160, 'Milk' => 180, 'Chocolate Sauce' => 30, 'Cup and Lid' => 1], ['topping']],
            'Cookies and Cream Shake' => ['4.95', '4.65', 'item-shake-cookies', 'Vanilla ice cream, milk, cookie crumb and chocolate.', ['Vanilla Ice Cream' => 160, 'Milk' => 180, 'Cookie Crumb' => 30, 'Chocolate Sauce' => 10, 'Cup and Lid' => 1], ['topping']],
        ],
        'Drinks' => [
            'Soft Drink Can' => ['1.60', '1.50', 'item-cola', 'Cola, 330 ml.', ['Cola Can' => 1], []],
            'Diet Cola Can' => ['1.60', '1.50', 'item-diet-cola', '330 ml, no sugar.', ['Diet Cola Can' => 1], []],
            'Orange Can' => ['1.60', '1.50', 'item-orange', '330 ml.', ['Orange Can' => 1], []],
            'Lemonade Can' => ['1.60', '1.50', 'item-lemonade', '330 ml.', ['Lemonade Can' => 1], []],
            'Still Water' => ['1.30', '1.20', 'item-water', '500 ml.', ['Still Water' => 1], []],
            'Apple Juice' => ['1.60', '1.50', 'item-apple-juice', '200 ml carton.', ['Apple Juice Carton' => 1], []],
            'Latte' => ['2.95', '2.75', 'item-latte', 'Double shot with steamed milk.', ['Coffee Beans' => 18, 'Milk' => 220, 'Cup and Lid' => 1], ['coffee']],
            'Tea' => ['1.95', '1.75', 'item-tea', 'English breakfast tea with milk.', ['Tea Bag' => 1, 'Milk' => 30, 'Cup and Lid' => 1], ['tea']],
        ],
        'Dips' => [
            'Garlic Mayo Dip' => ['0.90', '0.90', 'item-dip-garlic', 'A 45 ml pot.', ['Garlic Mayo' => 45, 'Dip Pot' => 1], []],
            'BBQ Dip' => ['0.90', '0.90', 'item-dip-bbq', 'A 45 ml pot.', ['BBQ Sauce' => 45, 'Dip Pot' => 1], []],
            'Peri-Peri Dip' => ['0.90', '0.90', 'item-dip-peri', 'A 45 ml pot. Hot.', ['Peri-Peri Sauce' => 45, 'Dip Pot' => 1], []],
            'Cheese Dip' => ['1.10', '1.10', 'item-dip-cheese', 'A 45 ml pot of warm cheese sauce.', ['Cheese Sauce' => 45, 'Dip Pot' => 1], []],
        ],
    ];

    private const COLD_DRINKS = ['Soft Drink Can' => '0', 'Diet Cola Can' => '0', 'Orange Can' => '0', 'Lemonade Can' => '0', 'Still Water' => '0', 'Apple Juice' => '0'];

    private const ANY_DRINK = self::COLD_DRINKS + ['Vanilla Shake' => '2.50', 'Strawberry Shake' => '2.50', 'Chocolate Shake' => '2.50', 'Cookies and Cream Shake' => '2.90'];

    private const ANY_SIDE = ['Fries' => '0', 'Peri-Peri Fries' => '0.50', 'Cheesy Fries' => '0.90', 'Sweet Potato Fries' => '0.90', 'Onion Rings' => '0.80', 'Loaded Fries' => '1.50'];

    private const ANY_BURGER = ['Classic Zinger Burger' => '0', 'Classic Beef Burger' => '0', 'Cheeseburger' => '0', 'Chicken Mayo Burger' => '0', 'Peri-Peri Chicken Burger' => '0.50',
        'Crispy Fish Burger' => '0.50', 'Falafel Burger' => '0', 'Halloumi Burger' => '0.80', 'Plant-Based Burger' => '1.20', 'Buffalo Chicken Burger' => '0.80', 'Korean Chicken Burger' => '1.20',
        'Mushroom Swiss Burger' => '1.50', 'Double Cheese Smash Burger' => '1.50', 'Jalapeño Heat Burger' => '1.50', 'Smoky BBQ Bacon Burger' => '1.90', 'Triple Stack Burger' => '3.50'];

    /** Meal => eat-in price, takeaway price, photo, description, choices: name => how many, dish => extra charge. */
    public const MEALS = [
        'Burger Meal' => ['11.50', '10.75', 'burger-meal', 'Any burger with a side and a drink.',
            ['Pick a burger' => [1, self::ANY_BURGER], 'Pick a side' => [1, self::ANY_SIDE], 'Pick a drink' => [1, self::ANY_DRINK]]],
        'Wrap Meal' => ['10.95', '10.25', 'item-wrap-meal', 'Any wrap with a side and a drink.',
            ['Pick a wrap' => [1, ['Peri-Peri Chicken Wrap' => '0', 'Crispy Chicken Wrap' => '0', 'Falafel Wrap' => '0', 'Cheeseburger Wrap' => '0.50']], 'Pick a side' => [1, self::ANY_SIDE], 'Pick a drink' => [1, self::ANY_DRINK]]],
        'Chicken Box Meal' => ['9.75', '9.25', 'item-chicken-meal', 'Tenders, wings or bites with a side and a drink.',
            ['Pick your chicken' => [1, ['Chicken Tenders' => '0', 'BBQ Wings' => '0.30', 'Buffalo Wings' => '0.30', 'Chicken Bites' => '0']], 'Pick a side' => [1, self::ANY_SIDE], 'Pick a drink' => [1, self::ANY_DRINK]]],
        'Kids Meal' => ['5.95', '5.50', 'burger-fries', 'A small main with fries and a drink.',
            ['Pick a main' => [1, ['Mini Cheeseburger' => '0', 'Fish Fingers' => '0']], 'Side' => [1, ['Fries' => '0']], 'Pick a drink' => [1, ['Apple Juice' => '0', 'Still Water' => '0', 'Lemonade Can' => '0']]]],
        'Family Box' => ['36.00', '33.50', 'burger-trio', 'Four burgers, wings, three fries and four cans.',
            ['First two burgers' => [2, self::ANY_BURGER], 'Next two burgers' => [2, self::ANY_BURGER], 'Pick your wings' => [1, ['BBQ Wings' => '0', 'Buffalo Wings' => '0']],
                'Fries for the table' => [3, ['Fries' => '0', 'Peri-Peri Fries' => '0.50']], 'Four cans' => [4, ['Soft Drink Can' => '0', 'Diet Cola Can' => '0', 'Orange Can' => '0', 'Lemonade Can' => '0']]]],
    ];

    /** Category => photo and text in the customer app. The dishes' own names decide the rest. */
    public const CATEGORIES = [
        'Meals' => ['burger-meal', 'A main with a side and a drink'],
        'Beef Burgers' => ['burger-dark', 'Pressed onto a very hot grill'],
        'Chicken Burgers' => ['item-chicken-burger', 'Crispy, grilled or hot'],
        'Fish and Veggie' => ['item-falafel-burger', 'Falafel, halloumi, plant-based and fish'],
        'Wraps' => ['item-wrap', 'Rolled to order'],
        'Chicken' => ['wings', 'Tenders, wings and bites'],
        'Sides' => ['item-loaded-fries', 'Fries, rings and things to share'],
        'Salads' => ['item-chicken-salad', 'Fresh and crunchy'],
        'Kids' => ['item-mini-burger', 'Smaller plates for smaller people'],
        'Desserts' => ['item-sundae', 'Something sweet to finish'],
        'Milkshakes' => ['item-shake-strawberry', 'Real ice cream and cold milk'],
        'Drinks' => ['item-lemonade', 'Cold cans, juice, coffee and tea'],
        'Dips' => ['item-dip-bbq', 'One for every side'],
    ];

    /** The two lists customers see first, in order. */
    public const LIKED = ['Double Cheese Smash Burger', 'Peri-Peri Chicken Wrap', 'Loaded Fries', 'Classic Zinger Burger', 'Mozzarella Sticks', 'Family Box'];

    public const FEATURED = ['Burger Meal', 'Korean Chicken Burger', 'Double Cheese Smash Burger', 'Cookies and Cream Shake', 'Family Box'];

    /** @return array<string, string> photo by dish and meal */
    public static function photos(): array
    {
        return array_map(fn (array $dish) => $dish[2], array_merge(self::MEALS, ...array_values(self::ITEMS)));
    }
}
