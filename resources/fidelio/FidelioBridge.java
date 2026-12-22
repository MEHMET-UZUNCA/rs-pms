import java.io.BufferedOutputStream;
import java.io.BufferedReader;
import java.io.FileDescriptor;
import java.io.FileOutputStream;
import java.io.InputStreamReader;
import java.io.PrintStream;
import java.math.BigDecimal;
import java.nio.charset.StandardCharsets;
import java.sql.Connection;
import java.sql.DriverManager;
import java.sql.ResultSet;
import java.sql.ResultSetMetaData;
import java.sql.SQLException;
import java.sql.Statement;
import java.sql.Timestamp;
import java.sql.Types;
import java.text.SimpleDateFormat;
import java.util.ArrayList;
import java.util.Calendar;
import java.util.LinkedHashMap;
import java.util.List;
import java.util.Locale;
import java.util.Map;
import java.util.Properties;
import java.util.TimeZone;
import java.util.concurrent.BlockingQueue;
import java.util.concurrent.LinkedBlockingQueue;
import java.util.concurrent.ScheduledExecutorService;
import java.util.concurrent.ScheduledFuture;
import java.util.concurrent.ScheduledThreadPoolExecutor;
import java.util.concurrent.TimeUnit;
import java.util.regex.Matcher;
import java.util.regex.Pattern;

/**
 * RS PMS ile Fidelio Suite8 (Oracle 19c) arasındaki JDBC köprüsü (docs/06 §6.6). PHP alt süreç olarak başlatır; Oracle'ın resmî thin sürücüsü
 * (ojdbc8 19.x ya da ojdbc6 11.2 + orai18n) sınıf yolundadır. Tek dosya, bağımlılık yok; scripts/fidelio-surucu.sh derler.
 *
 * Protokol: stdin'den satır başına bir JSON nesnesi, stdout'a satır başına bir JSON değeri (yalnız ASCII; Türkçe harfler \\u kaçışlı).
 *   {"op":"probe"}                                → {"ok":"probe","bridge":..,"java":..,"tz":..,"driver":..,"orai18n":true|false}
 *   {"op":"connect","host","port","service","form":"auto|service|sid","user","password","login_timeout"}
 *                                                 → {"ok":"connected","version":..,"form":"service|sid","driver":..}
 *   {"op":"query","sql","timeout","fetch"}        → {"cols":[..]}, satır başına [..] dizisi, {"end":satır,"ms":süre}
 *   {"op":"close"}                                → çıkış
 *   Hata: {"error":ileti,"ora":ORA kodu|null,"code":sürücü kodu|null,"kind":"connect|query|timeout|denied|protocol"}
 *
 * Güvenlik: parola yalnız stdin'den gelir (argümanda, ortamda yok); hiçbir çıktıya, hata iletisine yazılmaz (iletide tırnak içindeki değerler
 * ve parola "…" olur). Bağlantı salt okunur, autocommit kapalı, her sorgudan sonra rollback; yalnız tek bir SELECT kabul edilir. Sorgu
 * zaman aşımı sürücüye verilir (setQueryTimeout) ve ayrıca köprünün bekçisi sorguyu iptal eder, kapanmazsa süreci sonlandırır. stdin
 * kapanınca ya da üst süreç ölünce köprü kendini hemen sonlandırır (kill -9 sonrası artık süreç kalmaz).
 */
public final class FidelioBridge {
    static final String VERSION = "2";

    private static PrintStream out;
    private static volatile String secret = "";
    private static final Object LOCK = new Object();
    private static final Pattern HOST = Pattern.compile("^[A-Za-z0-9](?:[A-Za-z0-9.-]{0,251}[A-Za-z0-9])?$");
    private static final Pattern SERVICE = Pattern.compile("^[A-Za-z0-9][A-Za-z0-9._#$-]{0,127}$");
    private static final Pattern USER = Pattern.compile("^[A-Za-z][A-Za-z0-9_#$]{0,127}$");
    private static final Pattern ORA = Pattern.compile("ORA-(\\d{5})");
    private static final Pattern SELECT = Pattern.compile("(?is)^\\s*SELECT\\s.*");
    private static final Pattern FOR_UPDATE = Pattern.compile("(?i)\\bFOR\\s+UPDATE\\b");

    private FidelioBridge() {}

    public static void main(String[] args) throws Exception {
        out = new PrintStream(new BufferedOutputStream(new FileOutputStream(FileDescriptor.out), 1 << 16), false, "US-ASCII");
        Thread.setDefaultUncaughtExceptionHandler((t, e) -> fatal("protocol", e));
        BlockingQueue<String> lines = new LinkedBlockingQueue<>();
        startStdinReader(lines);
        startParentWatch();
        ScheduledExecutorService watchdog = new ScheduledThreadPoolExecutor(1, r -> {
            Thread t = new Thread(r, "fidelio-bridge-watchdog");
            t.setDaemon(true);
            return t;
        });
        Connection db = null;
        while (true) {
            String line = lines.take();
            Map<String, Object> msg;
            try {
                msg = Json.parseObject(line);
            } catch (RuntimeException e) {
                error("Geçersiz istek satırı (JSON değil).", null, null, "protocol");
                continue;
            }
            String op = str(msg, "op");
            if ("close".equals(op)) {
                break;
            } else if ("probe".equals(op)) {
                probe();
            } else if ("connect".equals(op)) {
                if (db != null) {
                    error("Bağlantı zaten açık.", null, null, "protocol");
                    continue;
                }
                db = connect(msg);
            } else if ("query".equals(op)) {
                if (db == null) {
                    error("Önce bağlantı kurulmalı.", null, null, "protocol");
                    continue;
                }
                query(db, msg, watchdog);
            } else {
                error("Bilinmeyen istek.", null, null, "protocol");
            }
        }
        if (db != null) {
            try {
                db.rollback();
                db.close();
            } catch (SQLException ignored) {
                // çıkılıyor
            }
        }
        out.flush();
        Runtime.getRuntime().halt(0);
    }

    /** stdin ayrı iş parçacığında okunur: üst süreç kapatınca (EOF) ya da öldüğünde köprü, sorgu sürerken bile hemen çıkar. */
    private static void startStdinReader(BlockingQueue<String> lines) {
        Thread t = new Thread(() -> {
            try {
                BufferedReader in = new BufferedReader(new InputStreamReader(System.in, StandardCharsets.UTF_8));
                String line;
                while ((line = in.readLine()) != null) {
                    if (!line.trim().isEmpty()) {
                        lines.put(line);
                    }
                }
            } catch (Exception ignored) {
                // okunamıyor: üst süreç yok
            }
            Runtime.getRuntime().halt(0);
        }, "fidelio-bridge-stdin");
        t.setDaemon(true);
        t.start();
    }

    /** Yedek: üst süreç ölürse (yeni üst init olur) köprü çıkar. */
    private static void startParentWatch() {
        ProcessHandle parent = ProcessHandle.current().parent().orElse(null);
        if (parent == null) {
            return;
        }
        Thread t = new Thread(() -> {
            while (true) {
                try {
                    Thread.sleep(1000);
                } catch (InterruptedException e) {
                    return;
                }
                if (!parent.isAlive()) {
                    Runtime.getRuntime().halt(0);
                }
            }
        }, "fidelio-bridge-parent");
        t.setDaemon(true);
        t.start();
    }

    private static void probe() {
        Map<String, Object> r = new LinkedHashMap<>();
        r.put("ok", "probe");
        r.put("bridge", VERSION);
        r.put("java", System.getProperty("java.version"));
        r.put("tz", TimeZone.getDefault().getID());
        String driver = null;
        try {
            java.sql.Driver d = (java.sql.Driver) Class.forName("oracle.jdbc.OracleDriver").getDeclaredConstructor().newInstance();
            Package p = d.getClass().getPackage();
            String impl = p != null ? p.getImplementationVersion() : null;
            driver = impl != null ? impl : d.getMajorVersion() + "." + d.getMinorVersion();
        } catch (Throwable e) {
            driver = null;
        }
        r.put("driver", driver);
        boolean i18n;
        try {
            Class.forName("oracle.i18n.text.converter.CharacterConverterOGS");
            i18n = true;
        } catch (Throwable e) {
            i18n = false;
        }
        r.put("orai18n", i18n);
        emit(Json.write(r));
    }

    private static Connection connect(Map<String, Object> msg) {
        String user = str(msg, "user");
        String password = str(msg, "password");
        secret = password == null ? "" : password;
        msg.remove("password");
        int loginTimeout = clamp(num(msg, "login_timeout", 20), 3, 120);
        String testUrl = "1".equals(System.getProperty("fidelio.bridge.test")) ? str(msg, "url") : null;
        List<String[]> attempts = new ArrayList<>();
        if (testUrl != null) {
            attempts.add(new String[] {"test", testUrl});
        } else {
            String host = str(msg, "host");
            String service = str(msg, "service");
            int port = num(msg, "port", 1521);
            String form = str(msg, "form");
            if (host == null || !HOST.matcher(host).matches() || port < 1 || port > 65535 || service == null || !SERVICE.matcher(service).matches()) {
                error("Sunucu, port ya da servis adı geçersiz.", null, null, "denied");
                return null;
            }
            if (user == null || !USER.matcher(user).matches()) {
                error("Kullanıcı adı geçersiz.", null, null, "denied");
                return null;
            }
            if (!"sid".equals(form)) {
                attempts.add(new String[] {"service", "jdbc:oracle:thin:@//" + host + ":" + port + "/" + service});
            }
            if (!"service".equals(form)) {
                attempts.add(new String[] {"sid", "jdbc:oracle:thin:@" + host + ":" + port + ":" + service});
            }
            try {
                Class.forName("oracle.jdbc.OracleDriver");
            } catch (Throwable e) {
                error("Oracle JDBC sürücüsü sınıf yolunda yok.", null, null, "connect");
                return null;
            }
        }
        DriverManager.setLoginTimeout(loginTimeout);
        Properties props = new Properties();
        if (user != null) {
            props.setProperty("user", user);
        }
        props.setProperty("password", secret);
        props.setProperty("oracle.net.CONNECT_TIMEOUT", String.valueOf(loginTimeout * 1000));
        props.setProperty("v$session.program", "rs-pms-bridge");
        SQLException last = null;
        for (int i = 0; i < attempts.size(); i++) {
            String[] a = attempts.get(i);
            try {
                Connection c = DriverManager.getConnection(a[1], props);
                c.setAutoCommit(false);
                try {
                    c.setReadOnly(true);
                } catch (SQLException ignored) {
                    // sürücü desteklemiyorsa SELECT denetimi ve rollback yeter
                }
                String product = c.getMetaData().getDatabaseProductName();
                if (product != null && product.toLowerCase(Locale.ROOT).contains("oracle")) {
                    try (Statement s = c.createStatement()) {
                        // Tarih ve ondalık biçimi sabit (SQL içindeki TO_CHAR / TO_DATE'ler bu biçime dayanır)
                        s.execute("ALTER SESSION SET NLS_DATE_FORMAT = 'YYYY-MM-DD HH24:MI:SS'");
                        s.execute("ALTER SESSION SET NLS_TIMESTAMP_FORMAT = 'YYYY-MM-DD HH24:MI:SS'");
                        s.execute("ALTER SESSION SET NLS_NUMERIC_CHARACTERS = '.,'");
                    }
                }
                Map<String, Object> r = new LinkedHashMap<>();
                r.put("ok", "connected");
                r.put("version", firstLine(c.getMetaData().getDatabaseProductVersion()));
                r.put("form", a[0]);
                r.put("driver", c.getMetaData().getDriverName() + " " + c.getMetaData().getDriverVersion());
                emit(Json.write(r));
                return c;
            } catch (SQLException e) {
                last = e;
                Integer ora = oraCode(e);
                // Servis adı tanınmadıysa (12514) ya da SID bilinmiyorsa (12505) öbür biçim denenir
                if (ora == null || (ora != 12514 && ora != 12505)) {
                    break;
                }
            }
        }
        sqlError(last, "connect");
        return null;
    }

    private static void query(Connection db, Map<String, Object> msg, ScheduledExecutorService watchdog) {
        String sql = str(msg, "sql");
        if (sql == null || !SELECT.matcher(sql).matches() || sql.indexOf(';') >= 0 || FOR_UPDATE.matcher(sql).find()) {
            error("Yalnız tek bir SELECT sorgusu çalıştırılır.", null, null, "denied");
            return;
        }
        int timeout = clamp(num(msg, "timeout", 300), 1, 3600);
        int fetch = clamp(num(msg, "fetch", 500), 10, 10000);
        long started = System.nanoTime();
        final boolean[] timedOut = {false};
        Statement st = null;
        ScheduledFuture<?> cancel = null;
        ScheduledFuture<?> kill = null;
        try {
            st = db.createStatement();
            final Statement running = st;
            st.setQueryTimeout(timeout);
            st.setFetchSize(fetch);
            // Bekçi: sürücünün zaman aşımı satır okurken (fetch) işlemeyebilir; süre dolunca iptal, 10 sn içinde dönmezse süreç biter
            cancel = watchdog.schedule(() -> {
                timedOut[0] = true;
                try {
                    running.cancel();
                } catch (Throwable ignored) {
                    // kill adımı kalır
                }
            }, timeout, TimeUnit.SECONDS);
            kill = watchdog.schedule(() -> {
                error("Sorgu " + timeout + " sn'de bitmedi, köprü durduruldu.", null, null, "timeout");
                Runtime.getRuntime().halt(4);
            }, timeout + 10L, TimeUnit.SECONDS);
            try (ResultSet rs = st.executeQuery(sql)) {
                ResultSetMetaData md = rs.getMetaData();
                int n = md.getColumnCount();
                List<Object> cols = new ArrayList<>(n);
                int[] types = new int[n + 1];
                for (int i = 1; i <= n; i++) {
                    String label = md.getColumnLabel(i);
                    cols.add((label == null || label.isEmpty() ? md.getColumnName(i) : label).toUpperCase(Locale.ROOT));
                    types[i] = md.getColumnType(i);
                }
                emit(Json.write(java.util.Collections.singletonMap("cols", cols)), false);
                long rows = 0;
                Calendar utc = Calendar.getInstance(TimeZone.getTimeZone("UTC"));
                SimpleDateFormat fmt = new SimpleDateFormat("yyyy-MM-dd HH:mm:ss", Locale.ROOT);
                fmt.setTimeZone(TimeZone.getTimeZone("UTC"));
                StringBuilder sb = new StringBuilder(256);
                while (rs.next()) {
                    sb.setLength(0);
                    sb.append('[');
                    for (int i = 1; i <= n; i++) {
                        if (i > 1) {
                            sb.append(',');
                        }
                        Json.value(sb, value(rs, i, types[i], utc, fmt));
                    }
                    sb.append(']');
                    emit(sb.toString(), false);
                    rows++;
                }
                Map<String, Object> end = new LinkedHashMap<>();
                end.put("end", rows);
                end.put("ms", (System.nanoTime() - started) / 1_000_000);
                emit(Json.write(end));
            }
        } catch (SQLException e) {
            if (timedOut[0]) {
                error("Sorgu " + timeout + " sn'de bitmedi, iptal edildi.", oraCode(e), null, "timeout");
            } else {
                Integer ora = oraCode(e);
                sqlError(e, ora != null && ora == 1013 ? "timeout" : "query");
            }
        } finally {
            if (cancel != null) {
                cancel.cancel(false);
            }
            if (kill != null) {
                kill.cancel(false);
            }
            try {
                if (st != null) {
                    st.close();
                }
                db.rollback();
            } catch (SQLException ignored) {
                // sonraki sorguda görülür
            }
        }
    }

    /** Değerler metin: tarih YYYY-MM-DD HH:MM:SS (saat dilimi kayması yok), sayı noktalı düz yazım, CLOB / LONG metin, ikili onaltılık. */
    private static String value(ResultSet rs, int i, int type, Calendar utc, SimpleDateFormat fmt) throws SQLException {
        switch (type) {
            case Types.DATE:
            case Types.TIMESTAMP:
            case Types.TIMESTAMP_WITH_TIMEZONE:
            case -101:   // Oracle TIMESTAMP WITH TIME ZONE
            case -102: { // Oracle TIMESTAMP WITH LOCAL TIME ZONE
                Timestamp t = rs.getTimestamp(i, utc);
                return t == null ? null : fmt.format(t);
            }
            case Types.NUMERIC:
            case Types.DECIMAL:
            case Types.INTEGER:
            case Types.BIGINT:
            case Types.SMALLINT:
            case Types.TINYINT:
            case Types.DOUBLE:
            case Types.FLOAT:
            case Types.REAL:
            case 100:    // BINARY_FLOAT
            case 101: {  // BINARY_DOUBLE
                try {
                    BigDecimal d = rs.getBigDecimal(i);
                    return d == null ? null : d.toPlainString();
                } catch (SQLException | NumberFormatException e) {
                    return rs.getString(i);
                }
            }
            case Types.BLOB:
            case Types.BINARY:
            case Types.VARBINARY:
            case Types.LONGVARBINARY: {
                byte[] b = rs.getBytes(i);
                if (b == null) {
                    return null;
                }
                StringBuilder hex = new StringBuilder(Math.min(b.length, 65536) * 2);
                for (int k = 0; k < Math.min(b.length, 65536); k++) {
                    hex.append(String.format("%02X", b[k]));
                }
                return hex.toString();
            }
            default:
                return rs.getString(i);
        }
    }

    // ------------------------------------------------------------------ çıktı

    private static void emit(String line) {
        emit(line, true);
    }

    private static void emit(String line, boolean flush) {
        synchronized (LOCK) {
            out.print(line);
            out.print('\n');
            if (flush) {
                out.flush();
            }
            if (out.checkError()) {   // stdout kapandı: üst süreç yok
                Runtime.getRuntime().halt(0);
            }
        }
    }

    private static void sqlError(SQLException e, String kind) {
        Integer code = null;
        if (e != null && e.getErrorCode() != 0) {
            code = e.getErrorCode();
        }
        error(e == null ? "Bağlantı kurulamadı." : e.getMessage(), oraCode(e), code, kind);
    }

    private static void error(String message, Integer ora, Integer code, String kind) {
        Map<String, Object> r = new LinkedHashMap<>();
        r.put("error", clean(message));
        r.put("ora", ora);
        r.put("code", code);
        r.put("kind", kind);
        emit(Json.write(r));
    }

    private static void fatal(String kind, Throwable e) {
        error(e.getClass().getSimpleName() + ": " + e.getMessage(), null, null, kind);
        Runtime.getRuntime().halt(5);
    }

    /** İleti değer taşımaz: tek satır, tırnak içleri ve parola "…", uzun sayılar "…", en çok 300 karakter. */
    static String clean(String message) {
        String m = message == null ? "" : message;
        if (!secret.isEmpty()) {
            m = m.replace(secret, "…");
        }
        m = m.replaceAll("\\s+", " ").replaceAll("(?i);?\\s*SQL statement:.*$", "").trim();
        m = m.replaceAll("'[^']*'", "'…'").replaceAll("\"[^\"]*\"", "\"…\"").replaceAll("\\b\\d{9,}\\b", "…");
        return m.length() > 300 ? m.substring(0, 300) : m;
    }

    private static Integer oraCode(Throwable e) {
        for (Throwable t = e; t != null; t = t.getCause()) {
            Matcher m = ORA.matcher(String.valueOf(t.getMessage()));
            if (m.find()) {
                return Integer.valueOf(m.group(1));
            }
            if (t instanceof SQLException) {
                int c = ((SQLException) t).getErrorCode();
                if (c > 0 && c < 17000 && String.valueOf(t.getClass().getName()).startsWith("java.sql")) {
                    return c;
                }
            }
        }
        return null;
    }

    private static String firstLine(String s) {
        if (s == null) {
            return null;
        }
        int nl = s.indexOf('\n');
        return (nl >= 0 ? s.substring(0, nl) : s).trim();
    }

    private static String str(Map<String, Object> m, String k) {
        Object v = m.get(k);
        return v == null ? null : String.valueOf(v);
    }

    private static int num(Map<String, Object> m, String k, int def) {
        Object v = m.get(k);
        if (v instanceof Number) {
            return ((Number) v).intValue();
        }
        try {
            return v == null ? def : Integer.parseInt(String.valueOf(v).trim());
        } catch (NumberFormatException e) {
            return def;
        }
    }

    private static int clamp(int v, int lo, int hi) {
        return Math.max(lo, Math.min(hi, v));
    }

    /** Küçük JSON okuyucu / yazıcı (bağımlılık yok). Çıktı yalnız ASCII. */
    static final class Json {
        private final String s;
        private int i;

        private Json(String s) {
            this.s = s;
        }

        @SuppressWarnings("unchecked")
        static Map<String, Object> parseObject(String text) {
            Json p = new Json(text);
            p.ws();
            Object v = p.read();
            p.ws();
            if (!(v instanceof Map) || p.i != p.s.length()) {
                throw new IllegalArgumentException("json");
            }
            return (Map<String, Object>) v;
        }

        private void ws() {
            while (i < s.length() && Character.isWhitespace(s.charAt(i))) {
                i++;
            }
        }

        private Object read() {
            ws();
            if (i >= s.length()) {
                throw new IllegalArgumentException("json");
            }
            char c = s.charAt(i);
            if (c == '{') {
                Map<String, Object> m = new LinkedHashMap<>();
                i++;
                ws();
                if (peek('}')) {
                    return m;
                }
                do {
                    ws();
                    String k = string();
                    ws();
                    expect(':');
                    m.put(k, read());
                    ws();
                } while (peek(','));
                expect('}');
                return m;
            }
            if (c == '[') {
                List<Object> l = new ArrayList<>();
                i++;
                ws();
                if (peek(']')) {
                    return l;
                }
                do {
                    l.add(read());
                    ws();
                } while (peek(','));
                expect(']');
                return l;
            }
            if (c == '"') {
                return string();
            }
            if (s.startsWith("true", i)) {
                i += 4;
                return Boolean.TRUE;
            }
            if (s.startsWith("false", i)) {
                i += 5;
                return Boolean.FALSE;
            }
            if (s.startsWith("null", i)) {
                i += 4;
                return null;
            }
            int start = i;
            while (i < s.length() && "+-0123456789.eE".indexOf(s.charAt(i)) >= 0) {
                i++;
            }
            if (start == i) {
                throw new IllegalArgumentException("json");
            }
            String n = s.substring(start, i);
            return n.matches("-?\\d{1,18}") ? (Object) Long.valueOf(n) : (Object) Double.valueOf(n);
        }

        private boolean peek(char c) {
            if (i < s.length() && s.charAt(i) == c) {
                i++;
                return true;
            }
            return false;
        }

        private void expect(char c) {
            if (!peek(c)) {
                throw new IllegalArgumentException("json");
            }
        }

        private String string() {
            expect('"');
            StringBuilder b = new StringBuilder();
            while (i < s.length()) {
                char c = s.charAt(i++);
                if (c == '"') {
                    return b.toString();
                }
                if (c != '\\') {
                    b.append(c);
                    continue;
                }
                char e = s.charAt(i++);
                switch (e) {
                    case 'n': b.append('\n'); break;
                    case 'r': b.append('\r'); break;
                    case 't': b.append('\t'); break;
                    case 'b': b.append('\b'); break;
                    case 'f': b.append('\f'); break;
                    case 'u': b.append((char) Integer.parseInt(s.substring(i, i + 4), 16)); i += 4; break;
                    default: b.append(e);
                }
            }
            throw new IllegalArgumentException("json");
        }

        static String write(Object v) {
            StringBuilder b = new StringBuilder();
            value(b, v);
            return b.toString();
        }

        static void value(StringBuilder b, Object v) {
            if (v == null) {
                b.append("null");
            } else if (v instanceof Boolean || v instanceof Integer || v instanceof Long) {
                b.append(v);
            } else if (v instanceof Map) {
                b.append('{');
                boolean first = true;
                for (Map.Entry<?, ?> e : ((Map<?, ?>) v).entrySet()) {
                    if (!first) {
                        b.append(',');
                    }
                    first = false;
                    value(b, String.valueOf(e.getKey()));
                    b.append(':');
                    value(b, e.getValue());
                }
                b.append('}');
            } else if (v instanceof List) {
                b.append('[');
                boolean first = true;
                for (Object o : (List<?>) v) {
                    if (!first) {
                        b.append(',');
                    }
                    first = false;
                    value(b, o);
                }
                b.append(']');
            } else {
                String s = String.valueOf(v);
                b.append('"');
                for (int k = 0; k < s.length(); k++) {
                    char c = s.charAt(k);
                    if (c == '"' || c == '\\') {
                        b.append('\\').append(c);
                    } else if (c < 0x20 || c > 0x7e) {
                        b.append(String.format("\\u%04x", (int) c));
                    } else {
                        b.append(c);
                    }
                }
                b.append('"');
            }
        }
    }
}
