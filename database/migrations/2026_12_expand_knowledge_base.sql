-- Expand Bilingual Knowledge Base (MySQL)
-- Replaces algaletech@yahoo.com with info@algaletech.com and upserts 7 comprehensive entries.

UPDATE ai_knowledge_base
SET content = REPLACE(content, 'algaletech@yahoo.com', 'info@algaletech.com'),
    updated_at = UTC_TIMESTAMP()
WHERE content LIKE '%algaletech@yahoo.com%';

UPDATE ai_knowledge_base
SET title = REPLACE(title, 'algaletech@yahoo.com', 'info@algaletech.com'),
    updated_at = UTC_TIMESTAMP()
WHERE title LIKE '%algaletech@yahoo.com%';

-- 1. brand_voice (en)
DELETE FROM ai_knowledge_base WHERE title = 'Algale Tech Company Profile, Leadership & Contact Directory (EN/AR)';
INSERT INTO ai_knowledge_base (category, title, content, lang, is_active, created_at, updated_at)
VALUES (
    'brand_voice',
    'Algale Tech Company Profile, Leadership & Contact Directory (EN/AR)',
    'Brand & Legal Names: Algale Tech Trading / Al Jaleel Tech Co. Ltd. (شركة الجعلي للتقنية والتجارة) — Brand Mark: ALGALE\nTagline & Philosophy: "Innovate, Integrate, Elevate" — "Engineered for Resilience • Powered by SpectraOps"\nHeadquarters & Footprint: Port Sudan, Red Sea State, Sudan (2 Enterprise Operations Hubs, plus regional operations in Omdurman / Khartoum).\nTrack Record: 12+ years of field IT & engineering leadership, 1-Year Hardware Manufacturing Warranty, single-vendor accountability across hardware sourcing, software licensing, and maintenance SLAs.\nLeadership & Contacts: Founder & CEO Ali Motasim Algale (BSc Computer Science & Engineering) | Official Email: info@algaletech.com | Website: https://www.algaletech.com | Phone & WhatsApp: +249 912 469 842 / +249 11 781 4746.\nBrand Voice Rules: Reply in the prospect''s exact language (Arabic or English). English: clear, consultative, engineering-led, emphasizing offline-first resilience, zero downtime, and data sovereignty. Arabic: professional Modern Standard Arabic blended naturally with Sudanese business terms (العمل بدون إنترنت، الدفع عبر بنكك وفوري وأوكاش، دعم فني محلي).',
    'en',
    1,
    UTC_TIMESTAMP(),
    UTC_TIMESTAMP()
);

-- 2. pricing (en)
DELETE FROM ai_knowledge_base WHERE title = 'Official Enterprise Software Tiers & USD Price List';
INSERT INTO ai_knowledge_base (category, title, content, lang, is_active, created_at, updated_at)
VALUES (
    'pricing',
    'Official Enterprise Software Tiers & USD Price List',
    'All official software and hardware quotes are denominated in USD ($). Quote these exact tiers:\n- ArcNav (Enterprise Maritime & Port Agency Platform):\n  * ArcNav Starter ($2,800.00 USD): 1 Branch, up to 5 Users, Manifest & Delivery Order (D/O) Clearance.\n  * ArcNav Standard ($3,500.00 USD): 1-2 Branches, up to 15 Users, Automated 7-Day Container Detention & Multi-Currency Treasury Engine.\n  * ArcNav Enterprise ($4,500.00 USD): Unlimited Branches & Users, Custom Liner Integration & Priority SLA.\n- Prism EDU (School & Campus ERP — https://prismedu.algaletech.com):\n  * Prism EDU Starter ($1,400.00 USD): Up to 500 Students, 4-Portal Campus ERP (Admin, Teachers, Students, Parents).\n  * Prism EDU Standard ($2,000.00 USD): Up to 1,000 Students, Vault Treasury & Staff Payroll modules.\n  * Prism EDU Enterprise ($3,000.00 USD): Up to 2,000+ Students, Multi-Campus Support & Enterprise SLA.\n- VendPulse (Retail, Supermarket & Restaurant POS):\n  * VendPulse Starter ($750.00 USD): 1 Store, 1 Server + 1 Client POS Terminal.\n  * VendPulse Standard ($1,050.00 USD): 1 Store, Server + 3 POS Terminals, native Bankak / Fawry / OCash payment tracking.\n  * VendPulse Enterprise ($1,600.00 USD): Multi-Branch Sync, up to 10 Terminals, Webhooks & Fleet Ops telemetry.\n- Additional Systems: BeamStock (QR & barcode warehouse inventory control, A4 batch sticker printing, live scanning, bin-to-bin transfers — custom quote); Spectra ERP (Modular ERP: Finance, Sales/CRM, Purchasing, Inventory, HR/Payroll, Analytics — custom quote); SpectraOps (Internal Proprietary Command Center — NOT FOR SALE).',
    'en',
    1,
    UTC_TIMESTAMP(),
    UTC_TIMESTAMP()
);

-- 3. product_catalog (en)
DELETE FROM ai_knowledge_base WHERE title = 'Official IT Hardware, Networking, Security & Installation Price List (USD)';
INSERT INTO ai_knowledge_base (category, title, content, lang, is_active, created_at, updated_at)
VALUES (
    'product_catalog',
    'Official IT Hardware, Networking, Security & Installation Price List (USD)',
    'All hardware carries a 1-Year Manufacturing Warranty:\n- Wireless PtP & Structured Networking: Ubiquiti NanoStation M5 5GHz Outdoor PtP CPE ($230.00 USD/unit), Ubiquiti Original PoE Injector Adapter ($48.00 USD/unit), Laxor UTP Cat6 Network Cable ($1.60 USD/meter), TP-Link 8-Port Desktop Network Switch ($28.00 USD/unit), RJ45 Connectors + Fiber Back Box & Wall Socket Kit ($35.00 USD/kit).\n- Security & Surveillance: Complete 4-Camera HD IP CCTV Kit + NVR Surveillance Setup ($380.00 USD/kit).\n- Engineering Labor & Commissioning: Field Installation, Termination & System Commissioning ($140.00 USD).\n- Additional Hardware & Six Enterprise Service Practice Areas: Commercial Starlink Gen 3 & Starlink Mini kits, D-Link routers/switches, POS terminals, thermal receipt printers, barcode scanners, office laser printers/photocopiers & toners; Cloud Architecture, Cybersecurity & Defense, Custom Enterprise Software, IT Infrastructure & NOC, Hardware Solutions, and Technical Consulting.',
    'en',
    1,
    UTC_TIMESTAMP(),
    UTC_TIMESTAMP()
);

-- 4. product_catalog (ar)
DELETE FROM ai_knowledge_base WHERE title = 'كتالوج الأنظمة البرمجية والحلول التقنية والأسعار الرسمية (AR)';
INSERT INTO ai_knowledge_base (category, title, content, lang, is_active, created_at, updated_at)
VALUES (
    'product_catalog',
    'كتالوج الأنظمة البرمجية والحلول التقنية والأسعار الرسمية (AR)',
    'شركة الجعلي للتقنية والتجارة (Algale Tech Trading) — بورتسودان وجميع أنحاء السودان:\n- منصة ArcNav لإدارة العمليات البحرية والتوكيلات الملاحية: Starter ($2,800) / Standard ($3,500) / Enterprise ($4,500).\n- نظام Prism EDU لإدارة المدارس والمؤسسات التعليمية (https://prismedu.algaletech.com): Starter ($1,400) / Standard ($2,000) / Enterprise ($3,000).\n- نظام VendPulse لنقاط البيع (السوبرماركت، المطاعم، المتاجر): Starter ($750) / Standard ($1,050) / Enterprise ($1,600) مع دعم بنكك وفوري وأوكاش والعمل بدون إنترنت.\n- أنظمة BeamStock لإدارة المستودعات بالباركود ورمز QR، ونظام Spectra ERP الشامل، وخدمات الشبكات اللاسلكية (Ubiquiti NanoStation M5) وكاميرات المراقبة (IP CCTV) وأنظمة Starlink بضمان مصنعي لمدة سنة.\n- التواصل الرسمي: info@algaletech.com | هاتف وواتساب: +249 912 469 842 / +249 11 781 4746.',
    'ar',
    1,
    UTC_TIMESTAMP(),
    UTC_TIMESTAMP()
);

-- 5. payment_methods (en)
DELETE FROM ai_knowledge_base WHERE title = 'Sudanese Settlement Channels & CFO Reconciliation Rules';
INSERT INTO ai_knowledge_base (category, title, content, lang, is_active, created_at, updated_at)
VALUES (
    'payment_methods',
    'Sudanese Settlement Channels & CFO Reconciliation Rules',
    'Approved channels: Bankak (Bank of Khartoum), Fawry (Faisal Islamic Bank), OCash (Omdurman National Bank), and Cash settlement at Port Sudan hub or upon verified delivery. Do NOT offer Visa or Mastercard as standard local checkout methods.\nProforma quotes are denominated in USD ($); settlements can be completed in USD or SDG at the agreed daily settlement rate (SDG conversions valid for 48 hours). Hardware orders require 50%-70% advance deposit upon order confirmation.\npayment-matcher must verify unique transaction_ref (flagging duplicates immediately as HIGH RISK) and compare amount_claimed against open invoice balance. payment-reminder sends Day-7 polite nudges and Day-14 firmer follow-ups.',
    'en',
    1,
    UTC_TIMESTAMP(),
    UTC_TIMESTAMP()
);

-- 6. compliance (en)
DELETE FROM ai_knowledge_base WHERE title = 'Enterprise Data Sovereignty, Security & Privacy Compliance';
INSERT INTO ai_knowledge_base (category, title, content, lang, is_active, created_at, updated_at)
VALUES (
    'compliance',
    'Enterprise Data Sovereignty, Security & Privacy Compliance',
    'Data Controller: Al Jaleel Tech Co. Ltd. (Algale Tech) — Official Compliance Email: info@algaletech.com | Phone: +249 912 469 842.\nZero-Trust Tenant Isolation across Prism EDU, VendPulse, BeamStock, and ArcNav; client data is never monetized or shared with third parties.\nTLS 1.3 in transit, AES-256 at rest, automated encrypted offsite backups, hardened Linux firewalls, RBAC, and 24/7 telemetry via SpectraOps. Clients retain full ownership of their records and may request export or deletion via info@algaletech.com.',
    'en',
    1,
    UTC_TIMESTAMP(),
    UTC_TIMESTAMP()
);

-- 7. sop (en)
DELETE FROM ai_knowledge_base WHERE title = 'First-Line Support & Field Diagnostics SOP (POS, Networking & Software)';
INSERT INTO ai_knowledge_base (category, title, content, lang, is_active, created_at, updated_at)
VALUES (
    'sop',
    'First-Line Support & Field Diagnostics SOP (POS, Networking & Software)',
    'Severity Triage: P1 Critical (POS checkout halted / server down / license lease expired), P2 High (printer/scanner failure / branch sync delay / PtP wireless link drop), P3 Normal (staff account setup / minor UI or report question).\nFirst-Line Checks: Verify server PC power, Ethernet link LEDs, local web/DB services (reminding clients that VendPulse and local deployments operate offline on LAN during internet outages), PoE injector LEDs, NanoStation signal alignment, and Windows default printer selection. Request error screenshots and remote support ID (AnyDesk/RustDesk) or escalate to info@algaletech.com / +249 912 469 842.',
    'en',
    1,
    UTC_TIMESTAMP(),
    UTC_TIMESTAMP()
);
