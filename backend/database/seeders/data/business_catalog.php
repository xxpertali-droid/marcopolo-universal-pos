<?php

/*
 * MarcoPolo Universal POS — demo business catalog.
 *
 * One catalog per configured business type (see App\Support\BusinessType).
 * Each type declares exactly 10 relevant categories and 10 realistic
 * Pakistani-market products per category (100 products per type).
 *
 * This data file is consumed by Database\Seeders\BusinessCatalogSeeder and is
 * intentionally separate so the catalog can be reviewed/edited without touching
 * the seeder logic. Names are real-world, PKR-market oriented.
 */

return [

    'grocery' => [
        ['name' => 'Rice & Grains', 'weighable' => true, 'perishable' => false, 'products' => [
            'Basmati Rice 5kg Bag', 'Basmati Rice 1kg Bag', 'Broken Rice 1kg', 'Sella Rice 5kg Bag',
            'Sella Rice 1kg', 'Brown Rice 1kg', 'Rice Pasta 500g', 'Daal Chana 1kg', 'Daal Masoor 1kg', 'Daal Moong 1kg',
        ]],
        ['name' => 'Cooking Oils', 'weighable' => true, 'perishable' => false, 'products' => [
            'Cooking Oil 5L Tin', 'Cooking Oil 1L Bottle', 'Sunflower Oil 5L Tin', 'Sunflower Oil 1L Bottle',
            'Canola Oil 1L Bottle', 'Olive Oil 500ml', 'Mustard Oil 1L', 'Banaspati Ghee 1kg', 'Butter Ghee 500g', 'Vegetable Ghee 2.5kg Tin',
        ]],
        ['name' => 'Spices', 'weighable' => true, 'perishable' => false, 'products' => [
            'Red Chilli Powder 200g', 'Turmeric Powder 200g', 'Cumin Powder 100g', 'Coriander Powder 200g',
            'Black Pepper 100g', 'Garam Masala 100g', 'Iodized Salt 1kg', 'Black Salt 200g', 'Carom Seeds 100g', 'Fenugreek Seeds 100g',
        ]],
        ['name' => 'Beverages', 'weighable' => false, 'perishable' => false, 'products' => [
            'Cola 1.5L', 'Lemon Lime 1.5L', 'Orange Juice 1L', 'Mango Juice 1L', 'Mineral Water 1.5L',
            'Mineral Water 0.5L', 'Green Tea 200g', 'Black Tea 200g', 'Instant Coffee 100g', 'Energy Drink 250ml',
        ]],
        ['name' => 'Dairy Products', 'weighable' => true, 'perishable' => true, 'products' => [
            'Fresh Milk 1L', 'Fresh Milk 500ml', 'Plain Yogurt 400g', 'Plain Yogurt 800g', 'Butter 200g',
            'Cheese Slices 200g', 'Cooking Cream 200ml', 'Lassi 500ml', 'Fresh Cream 500ml', 'Milk Powder 400g',
        ]],
        ['name' => 'Snacks', 'weighable' => false, 'perishable' => false, 'products' => [
            'Potato Chips 60g', 'Namkeen Mix 200g', 'Glucose Biscuits 100g', 'Salt Crackers 100g', 'Peanuts 200g',
            'Popcorn 100g', 'Potato Wafers 100g', 'Samosa Chips 200g', 'Nimco Mix 200g', 'Salted Peanuts 100g',
        ]],
        ['name' => 'Household Items', 'weighable' => false, 'perishable' => false, 'products' => [
            'Dishwash Liquid 500ml', 'Dishwash Bar 200g', 'Detergent Powder 1kg', 'Soap Bar 100g', 'Shampoo 200ml',
            'Toothpaste 100g', 'Toothbrush', 'Toilet Cleaner 500ml', 'Floor Cleaner 1L', 'Plastic Broom',
        ]],
        ['name' => 'Personal Care', 'weighable' => false, 'perishable' => false, 'products' => [
            'Face Wash 100ml', 'Body Lotion 200ml', 'Hair Oil 200ml', 'Talcum Powder 100g', 'Deodorant 150ml',
            'Shaving Cream 100g', 'Handwash 250ml', 'Hand Sanitizer 100ml', 'Sunscreen 100ml', 'Lip Balm',
        ]],
        ['name' => 'Frozen Foods', 'weighable' => true, 'perishable' => true, 'products' => [
            'Frozen Peas 500g', 'Frozen Corn 500g', 'Frozen Samosa 1kg', 'Frozen Paratha 5pc', 'Frozen Seekh Kebab 1kg',
            'Ice Cream 1L', 'Frozen Chicken Nuggets 1kg', 'Frozen Fries 1kg', 'Frozen Naan 5pc', 'Frozen Mixed Vegetables 1kg',
        ]],
        ['name' => 'Bakery Items', 'weighable' => false, 'perishable' => true, 'products' => [
            'Sandwich Bread 800g', 'Milk Bread 400g', 'Burger Buns 6pc', 'Plain Cake 500g', 'Rusks 400g',
            'Croissant 2pc', 'Fruit Cake 500g', 'Cupcake 4pc', 'Brown Bread 600g', 'Pita Bread 6pc',
        ]],
    ],

    'restaurant' => [
        ['name' => 'Burgers', 'weighable' => false, 'perishable' => false, 'products' => [
            'Zinger Burger', 'Beef Burger', 'Chicken Burger', 'Cheese Burger', 'Double Decker Burger',
            'Big Boss Burger', 'Grilled Chicken Burger', 'Club Sandwich', 'Chicken Fillet Burger', 'Shawarma Burger',
        ]],
        ['name' => 'Pizza', 'weighable' => false, 'perishable' => false, 'products' => [
            'Chicken Tikka Pizza (Medium)', 'Chicken Fajita Pizza (Medium)', 'Margherita Pizza (Medium)', 'Pepperoni Pizza (Medium)', 'BBQ Pizza (Medium)',
            'Supreme Pizza (Medium)', 'Vegetable Pizza (Medium)', 'Cheese Lover Pizza (Medium)', 'Chicken Malai Pizza (Medium)', 'Hawaiian Pizza (Medium)',
        ]],
        ['name' => 'BBQ', 'weighable' => false, 'perishable' => false, 'products' => [
            'Chicken Tikka (8pc)', 'Seekh Kebab (6pc)', 'Chicken Malai Boti (8pc)', 'Beef Bihari Kebab (6pc)', 'Chicken Malai Boti',
            'Beef Seekh Kebab (6pc)', 'Tandoori Chicken (Full)', 'Chicken Reshmi Kebab (6pc)', 'Chicken Wings (8pc)', 'Mutton Seekh Kebab (6pc)',
        ]],
        ['name' => 'Chinese', 'weighable' => false, 'perishable' => false, 'products' => [
            'Chicken Chow Mein', 'Beef Chow Mein', 'Chicken Fried Rice', 'Vegetable Fried Rice', 'Chicken Manchurian',
            'Beef Chili Dry', 'Chicken Noodles', 'Spring Rolls (6pc)', 'Sweet & Sour Chicken', 'Egg Fried Rice',
        ]],
        ['name' => 'Pakistani Food', 'weighable' => false, 'perishable' => false, 'products' => [
            'Chicken Biryani', 'Beef Biryani', 'Mutton Karahi (Full)', 'Chicken Karahi (Full)', 'Chicken Pulao',
            'Beef Nihari', 'Chicken Haleem', 'Daal Chawal', 'Chicken Handi (Full)', 'Mutton Chops (8pc)',
        ]],
        ['name' => 'Fast Food', 'weighable' => false, 'perishable' => false, 'products' => [
            'French Fries (Large)', 'Chicken Nuggets (8pc)', 'Fish & Chips', 'Chicken Sandwich', 'Zinger Paratha',
            'Beef Patty Burger', 'Samosa (4pc)', 'Mixed Pakora (6pc)', 'Chicken Hot Dog', 'Chicken Roll',
        ]],
        ['name' => 'Beverages', 'weighable' => false, 'perishable' => false, 'products' => [
            'Soft Drink 500ml', 'Sweet Lassi', 'Mint Margarita', 'Fresh Lime Soda', 'Rooh Afza Milk',
            'Green Tea (Pot)', 'Doodh Patti (Cup)', 'Mineral Water 500ml', 'Mango Shake', 'Cold Coffee',
        ]],
        ['name' => 'Desserts', 'weighable' => false, 'perishable' => true, 'products' => [
            'Kheer (Bowl)', 'Gulab Jamun (4pc)', 'Jalebi (250g)', 'Ras Malai (2pc)', 'Kulfi (2pc)',
            'Shahi Tukray (2pc)', 'Gajar Halwa (Bowl)', 'Vanilla Ice Cream (2 Scoop)', 'Fruit Salad (Bowl)', 'Chocolate Brownie',
        ]],
        ['name' => 'Breakfast', 'weighable' => false, 'perishable' => false, 'products' => [
            'Aloo Paratha (2pc)', 'Anda Paratha (2pc)', 'Halwa Puri (2pc)', 'Nihari (Breakfast)', 'Chana Chaat',
            'Dahi Bhalla (4pc)', 'Bun Kabab (2pc)', 'Omelette (2 Eggs)', 'Pancakes (3pc)', 'French Toast (2pc)',
        ]],
        ['name' => 'Side Orders', 'weighable' => false, 'perishable' => false, 'products' => [
            'Raita (Bowl)', 'Kachumber Salad', 'Green Salad', 'Garlic Bread (4pc)', 'Masala Fries',
            'Coleslaw (Bowl)', 'Mint Chutney', 'Tamarind Chutney', 'Mixed Pickle (Bowl)', 'Roasted Papad (2pc)',
        ]],
    ],

    'bakery' => [
        ['name' => 'Cakes', 'weighable' => true, 'perishable' => true, 'products' => [
            'Chocolate Fudge Cake 1kg', 'Vanilla Sponge Cake 1kg', 'Red Velvet Cake 1kg', 'Black Forest Cake 1kg', 'Lemon Drizzle Cake 1kg',
            'Carrot Cake 1kg', 'Coffee Cake 1kg', 'New York Cheesecake 1kg', 'Marble Cake 1kg', 'Pineapple Cake 1kg',
        ]],
        ['name' => 'Pastries', 'weighable' => false, 'perishable' => true, 'products' => [
            'Cream Horn', 'Chocolate Éclair', 'Apple Turnover', 'Mille-Feuille', 'Custard Slice',
            'Black Forest Slice', 'Strawberry Pastry', 'Mango Pastry', 'Almond Pastry', 'Fruit Pastry',
        ]],
        ['name' => 'Biscuits', 'weighable' => true, 'perishable' => false, 'products' => [
            'Butter Biscuits 250g', 'Chocolate Chip Biscuits 250g', 'Digestive Biscuits 250g', 'Marie Biscuits 250g', 'Shortbread 200g',
            'Bourbon Biscuits 250g', 'Coconut Biscuits 200g', 'Jeera Biscuits 200g', 'Oat Biscuits 200g', 'Wheat Biscuits 250g',
        ]],
        ['name' => 'Bread', 'weighable' => false, 'perishable' => true, 'products' => [
            'Sandwich Bread 800g', 'Milk Bread 400g', 'Whole Wheat Bread 600g', 'Brown Bread 600g', 'Garlic Bread 300g',
            'French Baguette', 'Multigrain Bread 600g', 'Sourdough Loaf 500g', 'Rye Bread 600g', 'Pita Bread 6pc',
        ]],
        ['name' => 'Donuts', 'weighable' => false, 'perishable' => true, 'products' => [
            'Glazed Donut', 'Chocolate Frosted Donut', 'Jam Filled Donut', 'Cinnamon Sugar Donut', 'Sprinkles Donut',
            'Boston Cream Donut', 'Honey Glazed Donut', 'Blueberry Donut', 'Strawberry Donut', 'Nutella Filled Donut',
        ]],
        ['name' => 'Cupcakes', 'weighable' => false, 'perishable' => true, 'products' => [
            'Vanilla Cupcake', 'Chocolate Cupcake', 'Red Velvet Cupcake', 'Lemon Cupcake', 'Carrot Cupcake',
            'Blueberry Cupcake', 'Strawberry Cupcake', 'Coffee Cupcake', 'Rainbow Cupcake', 'Coconut Cupcake',
        ]],
        ['name' => 'Cookies', 'weighable' => true, 'perishable' => false, 'products' => [
            'Chocolate Chip Cookies 250g', 'Oatmeal Raisin Cookies 250g', 'Peanut Butter Cookies 200g', 'Sugar Cookies 200g', 'Macadamia Cookies 200g',
            'Snickerdoodle 200g', 'Shortbread Cookies 200g', 'Butter Cookies 200g', 'Almond Cookies 200g', 'Double Chocolate Cookies 250g',
        ]],
        ['name' => 'Desserts', 'weighable' => false, 'perishable' => true, 'products' => [
            'Fudge Brownie (6pc)', 'Blondie (6pc)', 'Blueberry Muffin', 'Chocolate Chip Muffin', 'Éclair',
            'Fruit Trifle (Box)', 'Tiramisu (Slice)', 'Vanilla Panna Cotta', 'Crème Brûlée', 'Rice Pudding (Cup)',
        ]],
        ['name' => 'Savory Items', 'weighable' => false, 'perishable' => true, 'products' => [
            'Chicken Patty', 'Beef Patty', 'Bakery Samosa (4pc)', 'Chicken Puff Pastry', 'Vegetable Puff Pastry',
            'Cheese Croissant', 'Sausage Roll', 'Pizza Puff', 'Chicken Bun', 'Meat Pie',
        ]],
        ['name' => 'Special Orders', 'weighable' => true, 'perishable' => true, 'products' => [
            'Wedding Cake (3 Tier)', 'Custom Birthday Cake 2kg', 'Chocolate Truffle Cake 2kg', 'Photo Cake 2kg', 'Fondant Cake 2kg',
            'Gender Reveal Cake 2kg', 'Eid Special Cake 2kg', 'Christmas Cake 2kg', 'Gluten-Free Cake 2kg', 'Sugar-Free Cake 2kg',
        ]],
    ],

    'medical' => [
        ['name' => 'Pain Relievers', 'weighable' => false, 'perishable' => false, 'products' => [
            'Panadol 500mg (Strip)', 'Disprin 300mg (Strip)', 'Brufen 400mg (Strip)', 'Ponstan 250mg (Strip)', 'Saridon (Strip)',
            'Nuberol (Strip)', 'Cafpol 500mg (Strip)', 'Ultracet (Strip)', 'Arcoxia 90mg (Strip)', 'Celebrex 200mg (Strip)',
        ]],
        ['name' => 'Antibiotics', 'weighable' => false, 'perishable' => false, 'products' => [
            'Amoxil 500mg (Strip)', 'Augmentin 625mg (Strip)', 'Cefixime 400mg (Strip)', 'Ciprofloxacin 500mg (Strip)', 'Azithromycin 500mg (Strip)',
            'Flagyl 400mg (Strip)', 'Keflex 500mg (Strip)', 'Zithromax 250mg (Strip)', 'Clindamycin 300mg (Strip)', 'Doxycycline 100mg (Strip)',
        ]],
        ['name' => 'Gastro', 'weighable' => false, 'perishable' => false, 'products' => [
            'Gas-Pas (Strip)', 'Omeprazole 20mg (Strip)', 'Esomeprazole 40mg (Strip)', 'Nexium 40mg (Strip)', 'Motilium 10mg (Strip)',
            'Domperidone (Strip)', 'Rennie (Strip)', 'Gascon (Strip)', 'Loperamide 2mg (Strip)', 'ORS Sachet',
        ]],
        ['name' => 'Allergy & Cold', 'weighable' => false, 'perishable' => false, 'products' => [
            'Telfast 120mg (Strip)', 'Xyzal 5mg (Strip)', 'Zyrtec 10mg (Strip)', 'Cetirizine (Strip)', 'Benadryl (Strip)',
            'Sinarest (Strip)', 'Nasal Spray 20ml', 'Vicks VapoRub 50g', 'Strepsils (Lozenges)', 'Piriton (Strip)',
        ]],
        ['name' => 'Vitamins & Supplements', 'weighable' => false, 'perishable' => false, 'products' => [
            'Multivitamin (Strip)', 'Vitamin C 500mg (Strip)', 'Vitamin D 1000IU (Strip)', 'B-Complex (Strip)', 'Calcium + D3 (Strip)',
            'Iron + Folic Acid (Strip)', 'Omega-3 (Strip)', 'Zinc (Strip)', 'Biotin (Strip)', 'Vitamin E (Strip)',
        ]],
        ['name' => 'Diabetes & BP', 'weighable' => false, 'perishable' => false, 'products' => [
            'Metformin 500mg (Strip)', 'Glucophage 850mg (Strip)', 'Amlodipine 5mg (Strip)', 'Enapril 10mg (Strip)', 'Concor 5mg (Strip)',
            'Diamicron 30mg (Strip)', 'Januvia 100mg (Strip)', 'Forxiga 10mg (Strip)', 'Losartan 50mg (Strip)', 'Sitagliptin (Strip)',
        ]],
        ['name' => 'Skin Care', 'weighable' => false, 'perishable' => false, 'products' => [
            'Clotrimazole Cream 20g', 'Hydrocortisone Cream 15g', 'Betnovate Cream 20g', 'Fusidic Acid Cream 15g', 'Adapalene Gel 15g',
            'Cetaphil Cleanser 125ml', 'Moisturizing Lotion 200ml', 'Acne Gel 20g', 'Corticosteroid Cream 20g', 'Sunblock Lotion 100ml',
        ]],
        ['name' => 'Cough & Flu', 'weighable' => false, 'perishable' => false, 'products' => [
            'Robitussin Syrup 120ml', 'Benadryl Cough Syrup 120ml', 'Strepsils Lozenges', 'Surbex-Z (Strip)', 'Panadol Extra (Strip)',
            'Cough Drops', 'Vicks Formula 44 Syrup', 'Tylenol Cold (Strip)', 'Cetamol (Strip)', 'Ambrox Syrup 100ml',
        ]],
        ['name' => 'First Aid', 'weighable' => false, 'perishable' => false, 'products' => [
            'Band-Aid (Assorted)', 'Gauze Roll', 'Medical Tape', 'Antiseptic Solution 100ml', 'Cotton Wool 100g',
            'Burn Cream 25g', 'Surgical Gloves', 'Digital Thermometer', 'Povidone Iodine 50ml', 'Instant Cold Pack',
        ]],
        ['name' => 'Eye & Ear', 'weighable' => false, 'perishable' => false, 'products' => [
            'Lubricant Eye Drops 10ml', 'Cipro Eye Drops 5ml', 'Visine Eye Drops 10ml', 'Ofloxacin Ear Drops 10ml', 'Eye Ointment 5g',
            'Ear Wax Drops 10ml', 'Moxifloxacin Eye Drops 5ml', 'Carboxymethylcellulose Eye Drops 10ml', 'Timolol Eye Drops 5ml', 'Gentamicin Eye Drops 5ml',
        ]],
    ],

    'hotel' => [
        ['name' => 'Housekeeping Supplies', 'weighable' => false, 'perishable' => false, 'products' => [
            'Toilet Roll (4pk)', 'Tissue Box', 'Mini Shampoo 30ml', 'Mini Body Wash 30ml', 'Mini Soap Bar',
            'Shower Cap', 'Toothbrush Kit', 'Sewing Kit', 'Shoe Polish', 'Room Freshener 300ml',
        ]],
        ['name' => 'Bedding & Linen', 'weighable' => false, 'perishable' => false, 'products' => [
            'White Bed Sheet (Queen)', 'Pillow Case', 'Duvet Cover (Queen)', 'Bath Towel', 'Hand Towel',
            'Face Towel', 'Bed Runner', 'Mattress Protector', 'Wool Blanket', 'Cushion',
        ]],
        ['name' => 'Bathroom Amenities', 'weighable' => false, 'perishable' => false, 'products' => [
            'Bath Mat', 'Mini Toothpaste', 'Mini Mouthwash', 'Razor Kit', 'Cotton Pads',
            'Cotton Swabs', 'Hair Dryer (House)', 'Shower Gel 30ml', 'Mini Body Lotion', 'Vanity Kit',
        ]],
        ['name' => 'Mini Bar & Snacks', 'weighable' => false, 'perishable' => false, 'products' => [
            'Instant Coffee Sachet', 'Tea Sachet', 'Sugar Sachet', 'Creamer Sachet', 'Drinking Water 500ml',
            'Soda Can', 'Juice Carton', 'Chocolate Bar', 'Biscuit Pack', 'Nuts Pack',
        ]],
        ['name' => 'Guest Services', 'weighable' => false, 'perishable' => false, 'products' => [
            'Hotel Key Card', 'Welcome Drink Voucher', 'Newspaper (Daily)', 'Laundry Bag', 'Do Not Disturb Card',
            'Breakfast Voucher', 'Pool Towel', 'Umbrella', 'Bathrobe', 'Ironing Service Tag',
        ]],
        ['name' => 'Front Office', 'weighable' => false, 'perishable' => false, 'products' => [
            'Guest Folder', 'Stationery Pack', 'Complimentary Gift', 'WiFi Access Card', 'Wake-up Call Card',
            'Room Service Menu', 'Postcard', 'Postage Stamp', 'Luggage Tag', 'Check-in Form',
        ]],
        ['name' => 'Food & Beverage', 'weighable' => false, 'perishable' => true, 'products' => [
            'Room Service Menu Pack', 'Breakfast Basket', 'Fruit Basket', 'Cheese Platter', 'Sandwich Platter',
            'Tea Set (for two)', 'Coffee Set (for two)', 'Snack Basket', 'Juice Selection', 'Cocktail Set',
        ]],
        ['name' => 'Maintenance', 'weighable' => false, 'perishable' => false, 'products' => [
            'LED Bulb 9W', 'Fuse 13A', 'AA Battery (4pk)', 'AAA Battery (4pk)', 'Air Freshener Refill',
            'Mini Tool Kit', 'Paint Touch-up Kit', 'Door Lock Battery', 'Remote Control', 'Water Heater Element',
        ]],
        ['name' => 'Uniform & Linen', 'weighable' => false, 'perishable' => false, 'products' => [
            'Staff Shirt (Uniform)', 'Staff Apron', 'Chef Coat', 'Housekeeping Dress', 'Tablecloth',
            'Cloth Napkin', 'Kitchen Towel', 'Tea Towel', 'Doormat', 'Curtain (Pair)',
        ]],
        ['name' => 'Spa & Wellness', 'weighable' => false, 'perishable' => false, 'products' => [
            'Aromatherapy Oil 100ml', 'Massage Oil 200ml', 'Spa Candle Set', 'Spa Robe', 'Disposable Slippers',
            'Facial Cleanser 150ml', 'Body Scrub 250g', 'Herbal Spa Tea', 'Incense Sticks', 'Epsom Salt 500g',
        ]],
    ],

    'catering' => [
        ['name' => 'Rice & Biryani', 'weighable' => true, 'perishable' => false, 'products' => [
            'Chicken Biryani (Tray)', 'Beef Biryani (Tray)', 'Vegetable Biryani (Tray)', 'Chicken Pulao (Tray)', 'Mutton Pulao (Tray)',
            'Sella Rice (Tray)', 'Sindhi Biryani (Tray)', 'Kabuli Pulao (Tray)', 'Qabuli Biryani (Tray)', 'Plain White Rice (Tray)',
        ]],
        ['name' => 'BBQ & Grills', 'weighable' => true, 'perishable' => false, 'products' => [
            'Chicken Tikka (per kg)', 'Seekh Kebab (per kg)', 'Chicken Malai Boti (per kg)', 'Beef Bihari Kebab (per kg)', 'Chicken Malai (per kg)',
            'Tandoori Chicken (per piece)', 'Beef Bihari (per kg)', 'Chicken Wings (per kg)', 'Fish Tikka (per kg)', 'Mutton Chops (per kg)',
        ]],
        ['name' => 'Karahi & Curries', 'weighable' => true, 'perishable' => false, 'products' => [
            'Chicken Karahi (per kg)', 'Mutton Karahi (per kg)', 'Chicken Handi (per kg)', 'Butter Chicken (per kg)', 'Beef Karahi (per kg)',
            'Palak Chicken (per kg)', 'Kofta Curry (per kg)', 'Daal Ghee (per kg)', 'Chana Daal (per kg)', 'Aloo Gosht (per kg)',
        ]],
        ['name' => 'Breads & Naan', 'weighable' => false, 'perishable' => false, 'products' => [
            'Tandoori Naan (per pc)', 'Garlic Naan (per pc)', 'Roghni Naan (per pc)', 'Plain Naan (per pc)', 'Paratha (per pc)',
            'Kulcha (per pc)', 'Sheermal (per pc)', 'Taftan (per pc)', 'Rumali Roti (per pc)', 'Kandahari Naan (per pc)',
        ]],
        ['name' => 'Desserts', 'weighable' => true, 'perishable' => true, 'products' => [
            'Kheer (per kg)', 'Gulab Jamun (per kg)', 'Jalebi (per kg)', 'Ras Malai (per kg)', 'Gajar Halwa (per kg)',
            'Zarda (per kg)', 'Shahi Tukray (per kg)', 'Kulfi (per pc)', 'Custard (per kg)', 'Firni (per kg)',
        ]],
        ['name' => 'Snacks & Appetizers', 'weighable' => false, 'perishable' => false, 'products' => [
            'Samosa (per pc)', 'Pakora (per kg)', 'Spring Rolls (per pc)', 'Chicken Patties (per pc)', 'Dahi Baray (per kg)',
            'Chana Chaat (per kg)', 'Fruit Chaat (per kg)', 'Chicken Kebab (per kg)', 'Potato Balls (per kg)', 'Cheese Balls (per kg)',
        ]],
        ['name' => 'Drinks & Beverages', 'weighable' => false, 'perishable' => false, 'products' => [
            'Soft Drink (bottle)', 'Sweet Lassi (jug)', 'Mint Margarita (jug)', 'Rooh Afza Milk (jug)', 'Mango Juice (jug)',
            'Mineral Water (bottle)', 'Green Tea (pot)', 'Coffee (pot)', 'Fresh Lime (jug)', 'Soft Drink (can)',
        ]],
        ['name' => 'Raita & Salad', 'weighable' => true, 'perishable' => true, 'products' => [
            'Raita (per kg)', 'Kachumber Salad (per kg)', 'Green Salad (per kg)', 'Cucumber Raita (per kg)', 'Boondi Raita (per kg)',
            'Russian Salad (per kg)', 'Coleslaw (per kg)', 'Fruit Salad (per kg)', 'Mint Chutney (per kg)', 'Tamarind Chutney (per kg)',
        ]],
        ['name' => 'Continental Menu', 'weighable' => true, 'perishable' => false, 'products' => [
            'Chicken Alfredo (Tray)', 'Beef Stroganoff (Tray)', 'Chicken Steak (per pc)', 'Grilled Fish (per pc)', 'Roast Chicken (per pc)',
            'Beef Steak (per pc)', 'Chicken Lasagna (Tray)', 'Mac & Cheese (Tray)', 'Garlic Bread (per pc)', 'Caesar Salad (per kg)',
        ]],
        ['name' => 'Seafood', 'weighable' => true, 'perishable' => true, 'products' => [
            'Fish Karahi (per kg)', 'Prawn Curry (per kg)', 'Fried Fish (per kg)', 'Fish Biryani (Tray)', 'Grilled Prawns (per kg)',
            'Masala Fish Tikka (per kg)', 'Crab Curry (per kg)', 'Lobster (per pc)', 'Fish Pulao (Tray)', 'Prawn Masala (per kg)',
        ]],
    ],

    'wholesale' => [
        ['name' => 'Rice & Grains (Bulk)', 'weighable' => true, 'perishable' => false, 'products' => [
            'Basmati Rice 25kg Bag', 'Sella Rice 25kg Bag', 'Broken Rice 25kg Bag', 'Rice 50kg Bag', 'Daal Chana 25kg Bag',
            'Daal Masoor 25kg Bag', 'Daal Moong 25kg Bag', 'Wheat 50kg Bag', 'Gram 25kg Bag', 'Barley 25kg Bag',
        ]],
        ['name' => 'Cooking Oils (Bulk)', 'weighable' => true, 'perishable' => false, 'products' => [
            'Cooking Oil 16L Tin', 'Sunflower Oil 16L Tin', 'Canola Oil 16L Tin', 'Banaspati 16L Tin', 'Mustard Oil 15L Tin',
            'Olive Oil 5L Tin', 'Palm Oil 18L Tin', 'Butter Ghee 16L Tin', 'Soybean Oil 16L Tin', 'Corn Oil 16L Tin',
        ]],
        ['name' => 'Sugar & Sweets', 'weighable' => true, 'perishable' => false, 'products' => [
            'White Sugar 50kg Bag', 'White Sugar 25kg Bag', 'Sugar 1kg (Carton 24)', 'Brown Sugar 25kg', 'Gur (Jaggery) 25kg',
            'Honey 5kg Jar', 'Glucose 25kg Bag', 'Candy 5kg Box', 'Chocolate Bars (Carton 48)', 'Chewing Gum (Carton 24)',
        ]],
        ['name' => 'Flour & Atta', 'weighable' => true, 'perishable' => false, 'products' => [
            'Chakki Atta 10kg Bag', 'Chakki Atta 5kg Bag', 'Maida 25kg Bag', 'Fine Atta 25kg Bag', 'Besan 25kg Bag',
            'Suji 25kg Bag', 'Corn Flour 25kg Bag', 'Rice Flour 25kg Bag', 'Whole Wheat Atta 25kg Bag', 'Rye Flour 25kg Bag',
        ]],
        ['name' => 'Beverages (Bulk)', 'weighable' => false, 'perishable' => false, 'products' => [
            'Cola (Case of 24)', 'Lemon Lime (Case of 24)', 'Mineral Water (Case of 24)', 'Energy Drink (Case of 24)', 'Juice Cartons (Case of 24)',
            'Soda (Case of 24)', 'Black Tea 5kg Box', 'Instant Coffee 5kg Box', 'Sports Drink (Case of 24)', 'Flavored Water (Case of 24)',
        ]],
        ['name' => 'Snacks & Confectionery', 'weighable' => false, 'perishable' => false, 'products' => [
            'Potato Chips (Case of 50)', 'Biscuits (Carton of 24)', 'Wafer (Carton of 24)', 'Chewing Gum (Carton of 12)', 'Chocolate Bars (Carton of 48)',
            'Candy (Carton of 24)', 'Namkeen (Carton of 24)', 'Popcorn (Carton of 12)', 'Toffee (Carton of 24)', 'Lollipops (Carton of 24)',
        ]],
        ['name' => 'Dairy & Frozen (Bulk)', 'weighable' => true, 'perishable' => true, 'products' => [
            'Milk Powder 25kg Bag', 'Cheese 5kg Block', 'Butter 5kg Block', 'Margarine 10kg Box', 'Frozen Peas 10kg Box',
            'Frozen Chicken 10kg Box', 'Ice Cream 5L Tub', 'Cream 5kg Tub', 'Yogurt 5kg Tub', 'Butter Ghee 5kg Tin',
        ]],
        ['name' => 'Cleaning & Hygiene (Bulk)', 'weighable' => true, 'perishable' => false, 'products' => [
            'Detergent 25kg Bag', 'Dishwash 5L Jar', 'Bleach 5L', 'Surface Cleaner 5L', 'Soap Bar (Carton of 72)',
            'Shampoo (Case of 24)', 'Toilet Cleaner 5L', 'Air Freshener (Case of 24)', 'Handwash (Case of 24)', 'Sanitizer (Case of 24)',
        ]],
        ['name' => 'Stationery & General', 'weighable' => false, 'perishable' => false, 'products' => [
            'A4 Copy Paper (Ream)', 'Notebooks (Bundle of 20)', 'Ballpoint Pens (Box of 50)', 'Markers (Box of 24)', 'Envelopes (Pack of 100)',
            'File Folders (Bundle of 12)', 'Stapler', 'Packing Tape (Carton of 48)', 'Glue (Case of 24)', 'Calculator',
        ]],
        ['name' => 'Poultry & Meat (Bulk)', 'weighable' => true, 'perishable' => true, 'products' => [
            'Whole Chicken (per kg)', 'Beef (per kg)', 'Mutton (per kg)', 'Chicken Breast (per kg)', 'Beef Mince (per kg)',
            'Mutton Mince (per kg)', 'Chicken Legs (per kg)', 'Chicken Wings (per kg)', 'Beef Cubes (per kg)', 'Fish (per kg)',
        ]],
    ],

    'retail' => [
        ['name' => 'Men\'s Apparel', 'weighable' => false, 'perishable' => false, 'products' => [
            'Cotton Casual Shirt', 'Formal Dress Shirt', 'Round Neck T-Shirt', 'Polo Shirt', 'Slim Fit Chinos',
            'Straight Fit Jeans', 'Dress Pants', 'Men\'s Kurta', 'Waistcoat', 'Casual Blazer',
        ]],
        ['name' => 'Women\'s Apparel', 'weighable' => false, 'perishable' => false, 'products' => [
            'Lawn Suit (2pc)', 'Embroidered Kurti', 'Shalwar Kameez', 'Maxi Dress', 'Casual Top',
            'Palazzo Pants', 'Printed Dupatta', 'Silk Saree', 'Unstitched Kameez Shalwar', 'Party Frock',
        ]],
        ['name' => 'Kids\' Apparel', 'weighable' => false, 'perishable' => false, 'products' => [
            'Baby Romper', 'Kids T-Shirt', 'Kids Formal Shirt', 'Kids Jeans', 'Kids Frock',
            'School Uniform', 'Kids Kurta', 'Baby Onesie', 'Kids Sweater', 'Kids Trouser',
        ]],
        ['name' => 'Footwear', 'weighable' => false, 'perishable' => false, 'products' => [
            'Men\'s Sandals', 'Women\'s Heels', 'Kids\' Sandals', 'Men\'s Sneakers', 'Women\'s Flats',
            'Comfort Slippers', 'Men\'s Formal Shoes', 'Sports Shoes', 'Ladies\' Khussa', 'School Shoes',
        ]],
        ['name' => 'Bags & Luggage', 'weighable' => false, 'perishable' => false, 'products' => [
            'School Backpack', 'Women\'s Handbag', 'Laptop Backpack', 'Duffel Bag', 'Suitcase (Cabin)',
            'Sling Bag', 'Leather Wallet', 'Tote Bag', 'Men\'s Belt', 'Card Holder',
        ]],
        ['name' => 'Watches & Accessories', 'weighable' => false, 'perishable' => false, 'products' => [
            'Wrist Watch (Men)', 'Smart Watch', 'Sunglasses', 'Cufflinks', 'Bracelet',
            'Necklace', 'Earrings', 'Hair Accessory', 'Perfume (Men)', 'Wallet (Men)',
        ]],
        ['name' => 'Cosmetics & Beauty', 'weighable' => false, 'perishable' => false, 'products' => [
            'Lipstick', 'Foundation', 'Kajal', 'Mascara', 'Blush',
            'Nail Polish', 'Face Powder', 'Sunscreen 100ml', 'Hair Serum', 'Perfume (Women)',
        ]],
        ['name' => 'Electronics & Gadgets', 'weighable' => false, 'perishable' => false, 'products' => [
            'Smartphone 128GB', 'Phone Case', 'Fast Charger', 'Power Bank 10000mAh', 'Earphones',
            'Bluetooth Speaker', 'Smartwatch (Fitness)', 'LED Bulb 9W', 'Extension Board (4-way)', 'USB-C Cable',
        ]],
        ['name' => 'Home Textiles', 'weighable' => false, 'perishable' => false, 'products' => [
            'Bedsheet Set (Queen)', 'Pillow Cover', 'Bath Towel', 'Hand Towel', 'Curtain (Pair)',
            'Table Cloth', 'Cushion Cover', 'Mattress Cover', 'Winter Blanket', 'Comforter (Queen)',
        ]],
        ['name' => 'Toys & Games', 'weighable' => false, 'perishable' => false, 'products' => [
            'Teddy Bear', 'Toy Car', 'Building Blocks', 'Doll', 'Puzzle (100pc)',
            'Remote Control Car', 'Board Game', 'Action Figure', 'Educational Toy', 'Soft Ball',
        ]],
    ],

    'general' => [
        ['name' => 'Electronics', 'weighable' => false, 'perishable' => false, 'products' => [
            'LED TV 32"', 'Smartphone 128GB', 'Laptop 15.6"', 'Bluetooth Speaker', 'Headphones',
            'Power Bank 10000mAh', 'Microwave Oven 25L', 'Electric Kettle 1.7L', 'Air Conditioner 1.5 Ton', 'Refrigerator 200L',
        ]],
        ['name' => 'Groceries', 'weighable' => true, 'perishable' => false, 'products' => [
            'Cooking Oil 1L', 'Sugar 1kg', 'Wheat Atta 5kg', 'Black Tea 200g', 'Basmati Rice 1kg',
            'Iodized Salt 1kg', 'Fresh Milk 1L', 'Sandwich Bread 800g', 'Eggs (Dozen)', 'Butter Ghee 1kg',
        ]],
        ['name' => 'Clothing', 'weighable' => false, 'perishable' => false, 'products' => [
            'Cotton T-Shirt', 'Formal Shirt', 'Straight Fit Jeans', 'Men\'s Kurta', 'Frock',
            'Hoodie', 'Winter Sweater', 'Socks (3pk)', 'Innerwear (2pk)', 'Baseball Cap',
        ]],
        ['name' => 'Household', 'weighable' => false, 'perishable' => false, 'products' => [
            'Plastic Broom', 'Cotton Mop', 'Plastic Bucket', 'Dustbin (Medium)', 'Detergent 1kg',
            'Dishwash Liquid 500ml', 'Soap Bar 100g', 'Air Freshener 300ml', 'Bath Towel', 'Bedsheet (Single)',
        ]],
        ['name' => 'Stationery', 'weighable' => false, 'perishable' => false, 'products' => [
            'A4 Notebook (200pg)', 'Ballpoint Pen', 'Pencil', 'Marker', 'A4 Copy Paper (Ream)',
            'Glue Stick', 'Stapler', 'Envelopes (Pack)', 'File Folder', 'Highlighter',
        ]],
        ['name' => 'Hardware', 'weighable' => false, 'perishable' => false, 'products' => [
            'Screwdriver Set', 'Claw Hammer', 'Adjustable Wrench', 'Drill Bit Set', 'Tape Measure 5m',
            'Nails (Box)', 'Screws (Box)', 'Door Hinge', 'Door Lock', 'Paint Brush Set',
        ]],
        ['name' => 'Personal Care', 'weighable' => false, 'perishable' => false, 'products' => [
            'Shampoo 200ml', 'Toothpaste 100g', 'Face Wash 100ml', 'Body Lotion 200ml', 'Deodorant 150ml',
            'Beauty Soap Bar 100g', 'Hand Sanitizer 100ml', 'Hair Oil 200ml', 'Talcum Powder 100g', 'Disposable Razor',
        ]],
        ['name' => 'Toys & Games', 'weighable' => false, 'perishable' => false, 'products' => [
            'Teddy Bear', 'Toy Car', 'Doll', 'Building Blocks', 'Puzzle (100pc)',
            'Remote Control Car', 'Board Game', 'Action Figure', 'Kite', 'Basketball',
        ]],
        ['name' => 'Footwear', 'weighable' => false, 'perishable' => false, 'products' => [
            'Men\'s Sandals', 'Women\'s Flats', 'Kids\' Sandals', 'Comfort Slippers', 'Sneakers',
            'Men\'s Formal Shoes', 'School Shoes', 'Ladies\' Khussa', 'Loafers', 'Sports Shoes',
        ]],
        ['name' => 'Services', 'weighable' => false, 'perishable' => false, 'products' => [
            'Delivery Service', 'Installation Service', 'Repair Service', 'Maintenance Contract', 'Cleaning Service',
            'Consultation (Hourly)', 'Monthly Subscription', 'Equipment Rental (Hourly)', 'Custom Order', 'Gift Wrapping',
        ]],
    ],
];
