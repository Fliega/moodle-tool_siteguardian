@tool @tool_siteguardian @javascript
Feature: Handle old courses with policies
  In order to give old courses a fair and predictable end
  As an administrator
  I need policies with a preview and a way to protect courses

  Background:
    Given the following "courses" exist:
      | fullname        | shortname | startdate      | enddate       |
      | Chemistry 2020  | C1        | ##1 Jan 2020## | ##1 Jul 2020## |
      | Biology copy    | C2        | ##1 Jan 2020## | ##1 Jul 2020## |
      | Present course  | C3        | ##yesterday##  | 0              |
    And the course "C1" was created 1500 days ago
    And the course "C2" was created 1500 days ago

  Scenario: Write a policy, look at its preview, switch it on and let it run
    Given I am on the "tool_siteguardian > Courses" page logged in as "admin"
    When I press "Add policy"
    And I set the following fields to these values:
      | Name        | Hide <b>old</b> ones, p<0.05 |
      | Age in days | 10                           |
    And I click on "Save changes" "button" in the "Add policy" "dialogue"
    Then I should see "Enter a number from" in the "Add policy" "dialogue"
    When I set the field "Age in days" to "200"
    And I click on "Save changes" "button" in the "Add policy" "dialogue"
    Then I should see "Off" in the "Hide <b>old</b> ones, p<0.05" "list_item"
    When I click on "Preview and switch on" "button" in the "Hide <b>old</b> ones, p<0.05" "list_item"
    Then I should see "Chemistry 2020" in the "Hide <b>old</b> ones, p<0.05" "dialogue"
    And I should not see "Present course" in the "Hide <b>old</b> ones, p<0.05" "dialogue"
    When I click on "Switch on" "button" in the "Hide <b>old</b> ones, p<0.05" "dialogue"
    Then I should see "On" in the "Hide <b>old</b> ones, p<0.05" "list_item"
    When I run the scheduled task "\tool_siteguardian\task\lifecycle_enforcer"
    And I am on the "tool_siteguardian > Courses" page
    And I click on "Make visible" "button" in the "//section[@aria-labelledby='siteguardian-courses']//tr[contains(., 'Chemistry 2020')]" "xpath_element"
    Then "Make visible" "button" should not exist in the "//section[@aria-labelledby='siteguardian-courses']//tr[contains(., 'Chemistry 2020')]" "xpath_element"

  Scenario: Add the recommended policies and delete one
    Given I am on the "tool_siteguardian > Courses" page logged in as "admin"
    When I press "Add recommended policies"
    Then I should see "Delete courses two years after their end"
    When I press "Delete Delete courses two years after their end"
    And I click on "Delete policy" "button" in the "Delete policy" "dialogue"
    Then I should not see "Delete courses two years after their end"
    And I should see "Hide courses half a year after their end"

  Scenario: Archive a test course
    Given I am on the "tool_siteguardian > Courses" page logged in as "admin"
    When I click on "[data-region='siteguardian-item']:not([disabled])" "css_element" in the "Biology copy" "table_row"
    And I press "Archive selected"
    And I click on "Run now" "button" in the "Archive empty and test courses" "dialogue"
    Then I should see "Archived" in the "//section[@aria-labelledby='siteguardian-courses']//tr[contains(., 'Biology copy')]" "xpath_element"
