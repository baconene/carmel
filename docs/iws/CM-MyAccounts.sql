-- =====================================================================
-- CM-MyAccounts : pull the real IWS definition from the F1_IWS_* tables
-- Use the results to fill in the IWS API Tester service + test cases.
-- Anchor key on every F1_IWS_SVC* table is IN_SVC_NAME (not IWS_NAME).
-- Run each block as its own result set (joining them all fans out).
-- =====================================================================

-- 1) Header  -> Service form: URL style, owner / resource category / URI component
SELECT s.IN_SVC_NAME,
       s.WEB_SVC_CLASS_FLG,      -- REST / SOAP  -> "Web service class"
       s.IWS_REST_VER_FLG,       -- REST engine 1.0 / 2.0 -> URL style rest_v1 / rest_v2
       s.OWNER_FLG,              -- owner; its URI part comes from the "Owner Configuration for REST Services" lookup
       s.RESOURCE_CAT_XFLG,      -- resource category; its URI part is on that extendable lookup
       s.URI_COMPONENT,          -- -> "IWS URI component"
       s.DFLT_OPER_NAME,
       s.ACTIVE_SW,
       s.TRACE_SW,
       s.DEBUG_SW,
       l.DESCR
  FROM F1_IWS_SVC   s
  LEFT JOIN F1_IWS_SVC_L l
         ON l.IN_SVC_NAME = s.IN_SVC_NAME
        AND l.LANGUAGE_CD = 'ENG'
 WHERE s.IN_SVC_NAME = 'CM-MyAccounts';

-- 2) Operations  -> one test case per operation: HTTP method + operation URI
SELECT o.SEQ_NUM,
       o.OPERATION_NAME,                          -- -> "IWS operation"
       NVL(hm.DESCR, o.REST_HTTP_METHOD_FLG) AS http_method,
       o.RESOURCE_URI                        AS operation_uri,   -- -> operation URI, {pathParams} included
       o.SCHEMA_NAME                         AS internal_service,
       CASE o.SCHEMA_TYPE_FLG
            WHEN 'F1BO' THEN 'Business Object'
            WHEN 'F1BS' THEN 'Business Service'
            WHEN 'F1SS' THEN 'Service Script'
            ELSE o.SCHEMA_TYPE_FLG
       END                                   AS internal_service_type,
       NVL(tt.DESCR, o.TRANS_TYPE_FLG)       AS transaction_type
  FROM F1_IWS_SVC_OPER o
  LEFT JOIN CI_LOOKUP hm ON hm.FIELD_NAME = 'REST_HTTP_METHOD_FLG' AND hm.FIELD_VALUE = o.REST_HTTP_METHOD_FLG
  LEFT JOIN CI_LOOKUP tt ON tt.FIELD_NAME = 'TRANS_TYPE_FLG'       AND tt.FIELD_VALUE = o.TRANS_TYPE_FLG
 WHERE o.IN_SVC_NAME = 'CM-MyAccounts'
 ORDER BY o.SEQ_NUM;

-- 3) Operation parameters  -> query / path params (XPath shows which schema field each maps to)
SELECT OPERATION_NAME, PARM_EXT_REF, OPER_PARM_XPATH, OPER_PARM_TYPE_FLG
  FROM F1_IWS_SVC_OPER_PARM
 WHERE IN_SVC_NAME = 'CM-MyAccounts'
 ORDER BY OPERATION_NAME;

SELECT OPERATION_NAME, SEQ_NUM, IWS_OPR_OPT_FLG, IWS_OPR_OPT_VAL
  FROM F1_IWS_SVC_OPER_OPT
 WHERE IN_SVC_NAME = 'CM-MyAccounts'
 ORDER BY OPERATION_NAME, SEQ_NUM;

-- 4) Schema (CLOB) -> request body shape + response fields for JSON-path / XML assertions
--    In SQL Developer open the CLOB cell to see it in full; in SQL*Plus use the SET LONG block below.
SELECT IWS_SCHEMA_NAME, IWS_SCHEMA_TYPE_FLG, DBMS_LOB.GETLENGTH(IWS_SCHEMA_DEFN) AS defn_len, IWS_SCHEMA_DEFN
  FROM F1_IWS_SVC_SCHEMA
 WHERE IN_SVC_NAME = 'CM-MyAccounts'
 ORDER BY IWS_SCHEMA_TYPE_FLG, IWS_SCHEMA_NAME;
-- No rows? The operation's SCHEMA_NAME (block 2) is the service script / BS / BO whose schema defines the payload.

-- SET LONG 100000000
-- SET LONGCHUNKSIZE 100000
-- SET PAGESIZE 0
-- SET LINESIZE 32767
-- SET TRIMSPOOL ON
-- SET FEEDBACK OFF
-- SPOOL CM-MyAccounts_schema.xml
-- SELECT IWS_SCHEMA_DEFN FROM F1_IWS_SVC_SCHEMA WHERE IN_SVC_NAME = 'CM-MyAccounts';
-- SPOOL OFF

-- 5) Recent runtime log  -> cross-check failures seen in the tester (needs TRACE_SW = 'Y')
SELECT SEQNO, LOG_DTTM, LOG_ENTRY_TYPE_FLG, USER_ID, MESSAGE_CAT_NBR, MESSAGE_NBR, DESCRLONG
  FROM F1_IWS_SVC_LOG
 WHERE IN_SVC_NAME = 'CM-MyAccounts'
   AND LOG_DTTM >= TRUNC(SYSDATE) - 7
 ORDER BY SEQNO DESC;
