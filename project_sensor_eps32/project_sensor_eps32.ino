/*
  Smart Indoor Environment Monitoring System
  ESP32 Firmware (HTTP version)

  Flow: ESP32 --(HTTP POST)--> PHP ingest.php --> SQLite --> Dashboard

  Features:
  - WiFiManager: AP mode config portal on first boot / when no saved WiFi
  - Preferences: stores WiFi credentials + thresholds persistently
  - Sensors: DHT11 (temp/humidity), MQ-2 (gas), LDR (light)
  - OLED display: shows live readings
  - Touch pad (GPIO 32 / T9): toggles alert on/off (local, no network round-trip needed)
  - Buzzer: triggered when threshold breached AND alert enabled
  - HTTP POST: sends sensor data periodically to your PHP backend
  - HTTP GET (optional): polls PHP for updated thresholds AND fan_status set from dashboard
  - Reset button (hold 5s): clears WiFi credentials, restarts into AP mode

  Libraries required (Install via Arduino Library Manager):
  - WiFiManager by tzapu
  - ArduinoJson by Benoit Blanchon
  - DHT sensor library by Adafruit (+ Adafruit Unified Sensor)
  - Adafruit SSD1306 + Adafruit GFX (for OLED)
  (HTTPClient and WiFi are built into the ESP32 core -- no install needed)
*/

#include <WiFi.h>
#include <WiFiManager.h>  // tzapu/WiFiManager
#include <HTTPClient.h>
#include <ArduinoJson.h>
#include <Preferences.h>
#include <DHT.h>
#include <Wire.h>
#include <Adafruit_GFX.h>
#include <Adafruit_SSD1306.h>

// ---------------- Pin Definitions ----------------
#define DHTPIN 4
#define DHTTYPE DHT11
#define MQ2_PIN 34           // analog pin
#define LDR_PIN 35           // analog pin
#define TOUCH_PIN T9         // GPIO 32 -- touch pad for alert toggle (T9 = touchRead channel 9)
#define TOUCH_THRESHOLD 400  // lower = touched; calibrate this for your finger/wire setup

#define BUZZER_PIN 25
#define RELAY_PIN 26
// ---------------- OLED ----------------
#define SCREEN_WIDTH 128
#define SCREEN_HEIGHT 64
#define OLED_RESET -1
unsigned long lastOLEDUpdate = 0;
Adafruit_SSD1306 display(SCREEN_WIDTH, SCREEN_HEIGHT, &Wire, OLED_RESET);

// ---------------- Objects ----------------
DHT dht(DHTPIN, DHTTYPE);
Preferences preferences;

// ---------------- Backend Config ----------------
// CHANGE THIS to wherever your PHP backend is running, e.g.:
//   "http://192.168.1.50:8000/api/ingest.php"   (PHP built-in server on your laptop)
//   "http://yourdomain.com/smartmonitor/api/ingest.php"
const char* INGEST_URL = "http://10.19.57.201/projectSensor/api/ingest.php";


String deviceId;

// ---------------- Configurable Settings (loaded from Preferences) ----------------
float tempThreshold = 35.0;        // degrees C
int gasThreshold = 300;            // raw analog/ppm-equivalent value
float humidityThreshold = 60.0;    //  humidity
int lightThreshold = 1000;         //  raw LDR value, higher = darker
int uploadInterval = 5000;         // ms between HTTP posts
int settingsPollInterval = 5000;  // ms between checking dashboard for new thresholds/fan_status

// ---------------- Runtime State ----------------
bool alertEnabled = true;

// Fan control: dashboard is the source of truth for "normal mode" fan control,
// but a dangerous gas reading still forces the fan on locally as a safety
// override even if the dashboard hasn't said so yet (and even if WiFi/server is unreachable).
bool fanStatusFromDashboard = false;  // last known fan_status from settings.php ("ON"/"OFF")
bool fanOn = false;                  // actual physical relay state each loop

unsigned long lastUpload = 0;
unsigned long lastSettingsPoll = 0;
unsigned long buttonPressStart = 0;
bool resetButtonHeld = false;

// ---------------- Setup ----------------
void setup() {
  Serial.begin(115200);

  pinMode(BUZZER_PIN, OUTPUT);
  pinMode(RELAY_PIN, OUTPUT);
  // Note: touch pins (TOUCH_PIN) need no pinMode() call -- touchRead() handles that internally
  digitalWrite(BUZZER_PIN, LOW);
  digitalWrite(RELAY_PIN, HIGH);   // fan OFF initially

  dht.begin();
  deviceId = getDeviceId();

  // OLED init
  if (!display.begin (SSD1306_SWITCHCAPVCC, 0x3C)) {
    Serial.println("OLED init failed");
  }
  display.clearDisplay();
  display.setTextSize(1);
  display.setTextColor(SSD1306_WHITE);
  display.setCursor(0, 0);
  display.println("Smart Monitor");
  display.println("Starting...");
  display.display();

  loadSettings();
  connectWiFi();
}

// ---------------- Load saved settings from Preferences ----------------
void loadSettings() {
  preferences.begin("settings", true);  // read-only mode
  tempThreshold = preferences.getFloat("tempThreshold", 35.0);
  gasThreshold = preferences.getInt("gasThreshold", 300);
  humidityThreshold = preferences.getFloat("humidityThreshold", 60.0);
  lightThreshold = preferences.getInt("lightThreshold", 1000);
  uploadInterval = preferences.getInt("uploadInterval", 5000);
  alertEnabled = preferences.getBool("alertEnabled", true);
  fanStatusFromDashboard = preferences.getBool("fanStatusDash", false);
  preferences.end();
}

// ---------------- WiFiManager AP-mode connect ----------------
void connectWiFi() {
  WiFiManager wm;
 
  display.clearDisplay();
  display.setCursor(0, 0);
  display.println("Connecting WiFi...");
  display.println("If AP mode:");
  display.println("SmartMonitor_Setup");
  display.display();
 
  bool result = wm.autoConnect("SmartMonitor_Setup", "12345678");
 
  if (!result) {
    Serial.println("Failed to connect, restarting...");
    ESP.restart();
  }
 
  Serial.println("Connected to WiFi");
  Serial.println(WiFi.localIP());
 
  display.clearDisplay();
  display.setCursor(0, 0);
  display.println("WiFi Connected!");
  display.println(WiFi.localIP().toString());
  display.display();
  delay(1500);
}


// ---------------- Classification logic ----------------
String classifyEnvironment(float temp, float humidity, int gas, int light) {
  String conditions = "";

  if (gas > gasThreshold) {
    conditions += "Dangerous - Poor Air Quality, ";
  }

  if (temp > tempThreshold && humidity < humidityThreshold) {
    conditions += "Hot and Dry, ";
  } else if (temp > tempThreshold) {
    conditions += "Hot, ";
  }

  if (light > lightThreshold) {
    conditions += "Dark, ";
  }

  if (conditions.length() == 0) {
    return "Normal";
  }

  // safely remove trailing ", "
  if (conditions.endsWith(", ")) {
    conditions.remove(conditions.length() - 2);
  }

  return conditions;
}


// ---------------- Main loop ----------------
void loop() {
  handleAlertButton();

  float temperature = dht.readTemperature();
  float humidity = dht.readHumidity();
  int gasValue = analogRead(MQ2_PIN);
  int lightValue = analogRead(LDR_PIN);

  if (isnan(temperature) || isnan(humidity)) {
    Serial.println("DHT read failed");
    temperature = 0;
    humidity = 0;
  }

  String status = classifyEnvironment(temperature, humidity, gasValue, lightValue);

  // Local alert: buzzer + LED, no network round-trip required
  bool shouldAlert = alertEnabled && (gasValue > gasThreshold || temperature > tempThreshold);
  digitalWrite(BUZZER_PIN, shouldAlert ? HIGH : LOW);

  // ---- Fan control: hybrid logic ----
  // Safety override: dangerous gas level forces fan ON locally, regardless of
  // dashboard state and even if the network/server is down.
  bool gasEmergency = (gasValue > gasThreshold);

  fanOn = gasEmergency || fanStatusFromDashboard;
  digitalWrite(RELAY_PIN, fanOn ? LOW : HIGH);

  if (millis() - lastOLEDUpdate > (unsigned long)uploadInterval) {
    lastOLEDUpdate = millis();
    updateOLED(temperature, humidity, gasValue, lightValue, status);
  }

  // Send data to PHP backend at the configured interval, only if WiFi is connected.
  // If WiFi/backend is down, we just skip this cycle -- no blocking retry loop.
  if (millis() - lastUpload > (unsigned long)uploadInterval) {
    lastUpload = millis();
    if (WiFi.status() == WL_CONNECTED) {
      sendData(temperature, humidity, gasValue, lightValue, status);
    } else {
      Serial.println("WiFi not connected -- skipping upload this cycle");
    }
  }

  // Periodically poll dashboard for updated thresholds + fan_status
  if (millis() - lastSettingsPoll > (unsigned long)settingsPollInterval) {
    lastSettingsPoll = millis();
    if (WiFi.status() == WL_CONNECTED) {
      pollSettings();
    }
  }
}

// ---------------- Send sensor JSON via HTTP POST ----------------
void sendData(float temp, float humidity, int gas, int light, String status) {
  HTTPClient http;
  http.begin(INGEST_URL);
  http.addHeader("Content-Type", "application/json");
  http.setTimeout(5000);

  StaticJsonDocument<256> doc;
  doc["device_id"] = deviceId;
  doc["temp"] = temp;
  doc["humidity"] = humidity;
  doc["gas"] = gas;
  doc["light"] = light;
  doc["alert_enabled"] = alertEnabled;
  doc["status"] = status;

  String body;
  serializeJson(doc, body);

  int httpCode = http.POST(body);

  if (httpCode > 0) {
    Serial.printf("POST sent, response code: %d\n", httpCode);
  } else {
    Serial.printf("POST failed, error: %s\n", http.errorToString(httpCode).c_str());
  }

  http.end();
}

// ---------------- Poll PHP for updated thresholds + fan_status ----------------
void pollSettings() {
  HTTPClient http;
  String SETTINGS_URL ="http://10.19.57.201/projectSensor/api/settings.php?device_id="+deviceId;
  http.begin(SETTINGS_URL);
  http.setTimeout(5000);

  int httpCode = http.GET();
  if (httpCode == 200) {
    String response = http.getString();

    StaticJsonDocument<512> doc;
    DeserializationError err = deserializeJson(doc, response);
    if (!err && !doc.containsKey("error")) {
      float newTemp = doc["temp_threshold"] | tempThreshold;
      int newGas = doc["gas_threshold"] | gasThreshold;
      float newHumidity = doc["humidity_threshold"] | humidityThreshold;
      int newLight = doc["light_threshold"] | lightThreshold;
      int newInterval = doc["upload_interval"] | uploadInterval;

      // fan_status comes from settings.php as the string "ON" or "OFF"
      bool newFanStatus = fanStatusFromDashboard;
      if (doc.containsKey("fan_status")) {
        String fanStr = doc["fan_status"].as<String>();
        newFanStatus = (fanStr == "ON" || fanStr == "1");
      }

      bool changed = false;

      if (newTemp != tempThreshold) {
        tempThreshold = newTemp;
        changed = true;
      }
      if (newGas != gasThreshold) {
        gasThreshold = newGas;
        changed = true;
      }
      if (newHumidity != humidityThreshold) {
        humidityThreshold = newHumidity;
        changed = true;
      }
      if (newLight != lightThreshold) {
        lightThreshold = newLight;
        changed = true;
      }
      if (newInterval != uploadInterval && newInterval > 0) {
        uploadInterval = newInterval;
        changed = true;
      }
      if (newFanStatus != fanStatusFromDashboard) {
        fanStatusFromDashboard = newFanStatus;
        changed = true;
        Serial.print("Fan status from dashboard -> ");
        Serial.println(fanStatusFromDashboard ? "ON" : "OFF");
      }

      if (changed) {
        preferences.begin("settings", false);
        preferences.putFloat("tempThreshold", tempThreshold);
        preferences.putInt("gasThreshold", gasThreshold);
        preferences.putFloat("humidityThreshold", humidityThreshold);
        preferences.putInt("lightThreshold", lightThreshold);
        preferences.putInt("uploadInterval", uploadInterval);
        preferences.putBool("fanStatusDash", fanStatusFromDashboard);
        preferences.end();

        Serial.println("Settings updated from dashboard");
        Serial.print("  tempThreshold=");
        Serial.println(tempThreshold);
        Serial.print("  gasThreshold=");
        Serial.println(gasThreshold);
        Serial.print("  humidityThreshold=");
        Serial.println(humidityThreshold);
        Serial.print("  lightThreshold=");
        Serial.println(lightThreshold);
        Serial.print("  uploadInterval=");
        Serial.println(uploadInterval);
        Serial.print("  fanStatusFromDashboard=");
        Serial.println(fanStatusFromDashboard);
      }
    }
  } else {
    Serial.printf("Settings poll failed, code: %d\n", httpCode);
  }

  http.end();
}


// ---------------- OLED update ----------------
void updateOLED(float temp, float humidity, int gas, int light, String status) {
  display.clearDisplay();
  display.setCursor(0, 0);
  display.print("T:");
  display.print(temp, 1);
  display.print("C  H:");
  display.print(humidity, 0);
  display.println("%");
  display.print("Gas: ");
  display.println(gas);
  display.print("Light: ");
  display.println(light);
  display.print("Alert: ");
  display.println(alertEnabled ? "ON" : "OFF");
  display.print("Fan: ");
  display.println(fanOn ? "ON" : "OFF");
  display.println(status);
  display.print("WiFi: ");
  display.println(WiFi.status() == WL_CONNECTED ? "OK" : "DOWN");
  display.display();
}

// ---------------- Touch pad: toggle alert on/off ----------------
void handleAlertButton() {
  static bool wasTouched = false;
  static unsigned long touchStart = 0;
  static bool longHoldTriggered = false;
  const unsigned long LONG_HOLD_MS = 5000;
 
  int touchVal = touchRead(TOUCH_PIN);
  bool isTouched = touchVal < TOUCH_THRESHOLD;
 
  if (isTouched) {
    if (!wasTouched) {
      // touch just started
      touchStart = millis();
      longHoldTriggered = false;
    } else {
      // still being held -- check for long-hold reset
      unsigned long heldFor = millis() - touchStart;
 
      if (!longHoldTriggered && heldFor > LONG_HOLD_MS) {
        longHoldTriggered = true;
        Serial.println("Long touch detected -- resetting WiFi credentials...");
        display.clearDisplay();
        display.setCursor(0, 0);
        display.println("Resetting WiFi...");
        display.display();
 
        WiFiManager wm;
        wm.resetSettings();
        delay(500);
        ESP.restart();
      }
    }
  } else {
    if (wasTouched && !longHoldTriggered) {
      // it was a short tap (released before the long-hold fired) -- toggle alert
      unsigned long heldFor = millis() - touchStart;
      if (heldFor < LONG_HOLD_MS) {
        alertEnabled = !alertEnabled;
        preferences.begin("settings", false);
        preferences.putBool("alertEnabled", alertEnabled);
        preferences.end();
        Serial.print("Short touch -> Alert ");
        Serial.println(alertEnabled ? "ENABLED" : "DISABLED");
      }
    }
  }
 
  wasTouched = isTouched;
}

String getDeviceId() {
  uint64_t chipid = ESP.getEfuseMac();

  char id[20];
  sprintf(id, "ESP32_%04X", (uint16_t)(chipid & 0xFFFF));

  return String(id);
}

