INSERT INTO roles (code,name) VALUES
('CUSTOMER','Customer'),('VENDOR_OWNER','Vendor owner'),('VENDOR_MANAGER','Vendor manager'),
('TECHNICIAN','Technician'),('SUPPORT','Customer support'),('VERIFIER','Vendor verification'),
('OPERATIONS','Operations and masters'),('FINANCE_MAKER','Finance maker'),
('FINANCE_APPROVER','Finance approver'),('SUPER_ADMIN','System administrator');

INSERT INTO cities (code,name) VALUES ('GOA','Goa'),('BLR','Bengaluru');

INSERT INTO service_areas (city_id,name,pin) VALUES
(1,'Panaji','403001'),(1,'Porvorim','403521'),(1,'Margao','403601'),
(2,'Indiranagar','560038'),(2,'Koramangala','560034'),(2,'Whitefield','560066');

INSERT INTO categories (code,name,sort_order) VALUES
('AC','AC service',10),('ELECTRICAL','Electrical',20),('PLUMBING','Plumbing',30),
('CLEANING','Cleaning',40),('APPLIANCES','Appliances',50),('CARPENTRY','Carpentry',60),
('PEST','Pest control',70),('PAINTING','Painting',80);

INSERT INTO services (category_id,code,name,description,duration_minutes) VALUES
(1,'AC_SERVICE','AC servicing','Filter cleaning and a basic performance check.',60),
(2,'FAN_INSTALL','Fan installation','Fit a customer-supplied ceiling fan and test it.',45),
(3,'LEAK_INSPECTION','Leak inspection','Find the source of a leak and review repair options.',45),
(4,'BATHROOM_CLEAN','Bathroom deep clean','Clean tiles, fixtures and other reachable surfaces.',90),
(5,'WASHER_CHECK','Washing machine check','Diagnose common faults and review repair options.',60),
(6,'DOOR_REPAIR','Door repair visit','Inspect hinges and fittings and perform minor adjustments.',60),
(7,'KITCHEN_PEST','Kitchen pest treatment','Target common household pests in one kitchen.',75),
(8,'PAINT_TOUCHUP','Wall touch-up visit','Touch up small marks with customer-supplied paint.',90);

INSERT INTO service_prices (service_id,city_id,tier,amount_minor,effective_from) VALUES
(1,1,'REGULAR',69900,'2026-01-01 00:00:00'),
(1,1,'PREMIUM',99900,'2026-01-01 00:00:00'),
(1,2,'REGULAR',79900,'2026-01-01 00:00:00'),
(1,2,'PREMIUM',109900,'2026-01-01 00:00:00'),
(2,1,'REGULAR',34900,'2026-01-01 00:00:00'),
(2,1,'PREMIUM',49900,'2026-01-01 00:00:00'),
(2,2,'REGULAR',44900,'2026-01-01 00:00:00'),
(2,2,'PREMIUM',59900,'2026-01-01 00:00:00'),
(3,1,'REGULAR',29900,'2026-01-01 00:00:00'),
(3,1,'PREMIUM',44900,'2026-01-01 00:00:00'),
(3,2,'REGULAR',39900,'2026-01-01 00:00:00'),
(3,2,'PREMIUM',54900,'2026-01-01 00:00:00'),
(4,1,'REGULAR',54900,'2026-01-01 00:00:00'),
(4,1,'PREMIUM',74900,'2026-01-01 00:00:00'),
(4,2,'REGULAR',64900,'2026-01-01 00:00:00'),
(4,2,'PREMIUM',84900,'2026-01-01 00:00:00'),
(5,1,'REGULAR',39900,'2026-01-01 00:00:00'),
(5,1,'PREMIUM',54900,'2026-01-01 00:00:00'),
(5,2,'REGULAR',49900,'2026-01-01 00:00:00'),
(5,2,'PREMIUM',64900,'2026-01-01 00:00:00'),
(6,1,'REGULAR',44900,'2026-01-01 00:00:00'),
(6,1,'PREMIUM',59900,'2026-01-01 00:00:00'),
(6,2,'REGULAR',54900,'2026-01-01 00:00:00'),
(6,2,'PREMIUM',69900,'2026-01-01 00:00:00'),
(7,1,'REGULAR',79900,'2026-01-01 00:00:00'),
(7,1,'PREMIUM',109900,'2026-01-01 00:00:00'),
(7,2,'REGULAR',89900,'2026-01-01 00:00:00'),
(7,2,'PREMIUM',119900,'2026-01-01 00:00:00'),
(8,1,'REGULAR',59900,'2026-01-01 00:00:00'),
(8,1,'PREMIUM',79900,'2026-01-01 00:00:00'),
(8,2,'REGULAR',69900,'2026-01-01 00:00:00'),
(8,2,'PREMIUM',89900,'2026-01-01 00:00:00');
